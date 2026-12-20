<?php
namespace AdmidioPlugin\Requirements\Service;

use Admidio\Components\Entity\Component;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\PhpIniUtils;
use AdmidioPlugin\Requirements\Database\RequirementsTables;
use AdmidioPlugin\Requirements\Entity\Activity;
use AdmidioPlugin\Requirements\Entity\RequirementType;
use AdmidioPlugin\Requirements\RequirementsPlugin;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Reader\Ods;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date as SpreadsheetDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * CSV/XLSX import of activities and their credited-period contributions (concept §12).
 *
 * The service is data-oriented, exactly as `ContactImportService` is: it takes rows and a mapping,
 * and knows nothing about a wizard, a session or a terminal. The web pages and
 * `requirements:import` are two adapters over the same three steps -
 *
 *   readFile()  the spreadsheet as an array of rows, with the §12 limits applied;
 *   analyse()   every row resolved and validated, writing **nothing**;
 *   import()    the same resolution again, each row persisted in its own transaction.
 *
 * `analyse()` is not a rehearsal of `import()` with the writes rolled back. It never constructs an
 * entity and never opens a transaction, so the preview cannot write even if something below it
 * misbehaves - which is the guarantee §12 asks for, and one a rollback-based preview cannot give:
 * `Database::rollback()` unwinds every open transaction, so a preview that relied on it would take
 * a surrounding one with it.
 *
 * `import()` resolves each row through the same method the preview used and then walks the same
 * decision, so the preview a reviewer confirmed and the import that follows cannot drift apart.
 */
final class ImportService
{
    /** @var array<string,class-string|null> */
    private const INPUT_READERS = array(
        'AUTO' => null,
        'XLSX' => Xlsx::class,
        'XLS' => Xls::class,
        'ODS' => Ods::class,
        'CSV' => Csv::class
    );

    /** @var array<int,string> */
    public const INPUT_ENCODINGS = array(
        'GUESS', 'UTF-8', 'UTF-16BE', 'UTF-16LE', 'UTF-32BE', 'UTF-32LE', 'CP1252', 'ISO-8859-1'
    );

    /** @var array<string,string> */
    public const CSV_DELIMITERS = array(',' => ',', ';' => ';', '\\t' => "\t", '|' => '|');

    /** @var array<int,string> */
    public const CSV_ENCLOSURES = array('AUTO', '"', "'");

    /**
     * The identifier columns that say which member a row belongs to. Only an administrator may map
     * them: §12 assigns a normal user's rows server-side. Several may be mapped, because a list of
     * attendees often has a member number for some people and only the name for others. Each row
     * uses the identifiers it has a value for, and they must all name the same member.
     *
     * A name is the pair, not one column: "Meier" identifies nobody, and splitting a single cell on
     * a space would be the fuzzy matching REQ-DEC-008 rules out. `last_name` stands for the pair
     * here, and `validateMapping()` refuses one half of it without the other.
     *
     * @var array<int,string>
     */
    public const MEMBER_FIELDS = array('user_uuid', 'user_login', 'user_id', 'last_name');

    /**
     * The prefix of the member identifier that is a profile field: `profile_membership_number` finds
     * the member whose MEMBERSHIP_NUMBER is the cell's value. It counts as one of MEMBER_FIELDS.
     */
    public const PROFILE_FIELD_PREFIX = 'profile_';

    /** @var array<int,string> */
    public const ACTIVITY_FIELDS = array(
        'title', 'description', 'url', 'location',
        'begin_date', 'begin_time', 'end_date', 'end_time', 'certificate_date',
        'attendance', 'comments', 'provider', 'status', 'source_key', 'duplicate', 'certificates'
    );

    /** The activity column each plain text field is copied to; the rest are parsed or resolved. */
    private const TEXT_COLUMNS = array(
        'title' => 'rqa_title',
        'description' => 'rqa_description',
        'url' => 'rqa_url',
        'location' => 'rqa_location',
        'comments' => 'rqa_comments'
    );

    /**
     * What happens to a row that repeats an existing activity: it is skipped, imported as another
     * activity, or it updates the existing one.
     *
     * @var array<int,string>
     */
    public const DUPLICATE_POLICIES = array('skip', 'create', 'update');

    /*
     * The §12 limits. A spreadsheet is parsed entirely in memory before a single row is looked at,
     * so a file that is too large has to be refused before it is loaded - the file size and the
     * worksheet count are therefore checked on the reader, and the shape of the data afterwards.
     */
    public const MAX_FILE_BYTES = 8388608;
    public const MAX_WORKSHEETS = 50;
    public const MAX_ROWS = 5000;
    public const MAX_COLUMNS = 200;
    public const MAX_CELLS = 250000;
    private const PARSE_TIME_LIMIT = 600;

    /** Excel day serials above this are not a date anybody imports; 60000 is in 2064. */
    private const MAX_EXCEL_SERIAL = 60000;

    /** @var array<int,array<int,array<string,mixed>>> per member, the requirement types they see, read once */
    private array $requirementTypes = array();

    /** @var array<int,array<string,mixed>>|null providers visible to the actor, read once */
    private ?array $providers = null;

    /**
     * @var array<string,mixed> member lookups already answered, keyed by the kind of lookup and its
     *     values: user ids, membership answers, name matches and the names of all members
     */
    private array $memberCache = array();

    /**
     * @var array<int,string> the profile fields the mapping identifies members by, as field id =>
     *     field name; the import page shows each member it names with their values of these fields
     */
    private array $identifierFields = array();

    /**
     * Whether a name that finds no member exactly is looked up again, allowing another spelling of
     * umlauts and accents ("Juergen" for "Jürgen") and only some of the first names ("Anna Muster"
     * for "Anna Maria Muster").
     */
    private bool $tolerantNames = true;

    /**
     * Letters that a decomposition into base letter and accent does not cover, or that is not
     * available without the intl extension, with their plain spelling. Lower case only: the names
     * are lowered first.
     */
    private const PLAIN_LETTERS = array(
        'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'ł' => 'l', 'đ' => 'd', 'ð' => 'd', 'þ' => 'th',
        'ı' => 'i', 'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ą' => 'a',
        'ă' => 'a', 'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ď' => 'd', 'è' => 'e', 'é' => 'e', 'ê' => 'e',
        'ë' => 'e', 'ę' => 'e', 'ě' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ľ' => 'l',
        'ĺ' => 'l', 'ñ' => 'n', 'ń' => 'n', 'ň' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ö' => 'o', 'ő' => 'o', 'ŕ' => 'r', 'ř' => 'r', 'ś' => 's', 'š' => 's', 'ş' => 's', 'ș' => 's',
        'ť' => 't', 'ţ' => 't', 'ț' => 't', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ű' => 'u',
        'ů' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z'
    );

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<int,string> */
    public static function inputFormats(): array
    {
        return array_keys(self::INPUT_READERS);
    }

    /**
     * The worksheets of a spreadsheet, without loading their cells.
     *
     * The wizard has to offer the sheet names before it can ask which one to import, and loading the
     * whole workbook to find out would pay the §12 parsing cost twice.
     *
     * @return array<int,string> empty for a CSV, which has no worksheets
     * @throws InvalidArgumentException
     */
    public function worksheets(string $filename, string $inputFormat = 'AUTO'): array
    {
        $reader = $this->reader($filename, $inputFormat);
        if ($reader instanceof Csv) {
            return array();
        }

        $names = $reader->listWorksheetNames($filename);
        if (count($names) > self::MAX_WORKSHEETS) {
            throw new InvalidArgumentException(
                'The file contains ' . count($names) . ' worksheets, more than the '
                . self::MAX_WORKSHEETS . ' this import accepts.'
            );
        }
        return $names;
    }

    /**
     * Read a supported import file into rows of cell values.
     *
     * Formulas are deliberately **not** calculated: an import that evaluated one would hand an
     * untrusted document a calculation engine. A formula cell reads as the result the spreadsheet
     * program stored with it instead, which is what the operator saw in that program. Calculating
     * would not even work for the common case of a formula that refers to another worksheet, since
     * only the selected one is loaded. A CSV file has no formulas, so a cell starting with "=" stays
     * text there.
     *
     * @param string $filename the path of the file to read
     * @param string $inputFormat AUTO to detect the format from the file, or one of the keys of INPUT_READERS
     * @param string $encoding the character encoding of a CSV file, '' for UTF-8 or GUESS to detect it
     * @param string $delimiter the field delimiter of a CSV file as a key of CSV_DELIMITERS, '' to detect it
     * @param string $enclosure the enclosure character of a CSV file, AUTO to detect it
     * @param string $worksheet the name or the zero-based index of the worksheet to read, '' for the first
     *                          visible one
     * @return array<int,array<int,mixed>>
     * @throws InvalidArgumentException
     */
    public function readFile(
        string $filename,
        string $inputFormat = 'AUTO',
        string $encoding = '',
        string $delimiter = '',
        string $enclosure = 'AUTO',
        string $worksheet = ''
    ): array {
        $reader = $this->reader($filename, $inputFormat);

        if ($reader instanceof Csv) {
            if ($encoding !== '' && !in_array($encoding, self::INPUT_ENCODINGS, true)) {
                throw new InvalidArgumentException('Unsupported CSV input encoding "' . $encoding . '".');
            }
            if ($delimiter !== '' && !array_key_exists($delimiter, self::CSV_DELIMITERS)) {
                throw new InvalidArgumentException('Unsupported CSV delimiter.');
            }
            if ($enclosure !== '' && !in_array($enclosure, self::CSV_ENCLOSURES, true)) {
                throw new InvalidArgumentException('Unsupported CSV enclosure.');
            }

            if ($encoding === 'GUESS') {
                $encoding = Csv::guessEncoding($filename);
            } elseif ($encoding === '') {
                $encoding = 'UTF-8';
            }
            $reader->setInputEncoding($encoding);

            if ($delimiter !== '') {
                $reader->setDelimiter(self::CSV_DELIMITERS[$delimiter]);
            }
            if ($enclosure !== 'AUTO') {
                $reader->setEnclosure($enclosure);
            }
        } elseif ($worksheet !== '' && !ctype_digit($worksheet)) {
            // Only the named sheet is parsed, so a workbook of fifty sheets costs one.
            $reader->setLoadSheetsOnly($worksheet);
        }

        // Only the values are wanted, so the styles, charts and drawings of an XLSX need not be
        // built at all - which is most of the parsing cost of a large workbook.
        $reader->setReadDataOnly(true);
        PhpIniUtils::startNewExecutionTimeLimit(self::PARSE_TIME_LIMIT);

        $spreadsheet = $reader->load($filename);
        if ($worksheet !== '') {
            $sheet = ctype_digit($worksheet)
                ? $spreadsheet->getSheet((int) $worksheet)
                : $spreadsheet->getSheetByName($worksheet);
        } else {
            $sheet = $this->firstVisibleSheet($spreadsheet);
        }
        if ($sheet === null) {
            throw new InvalidArgumentException('The worksheet "' . $worksheet . '" does not exist in this file.');
        }

        // Only the cells that hold data count: toArray() also covers columns and rows that merely
        // carry a format, and Excel writes a format for a whole row or column up to column XFD.
        $rows = $sheet->rangeToArray(
            'A1:' . $sheet->getHighestDataColumn() . $sheet->getHighestDataRow(),
            null,
            false,
            false
        );
        if (!$reader instanceof Csv) {
            $rows = $this->storedFormulaResults($sheet, $rows);
        }
        $spreadsheet->disconnectWorksheets();

        return $this->assertWithinLimits($rows);
    }

    /**
     * The worksheet an import reads when none is named: the first one the spreadsheet program shows.
     *
     * Workbooks often keep lookup tables or old data in hidden sheets in front of the visible one,
     * and the active sheet is only the one that happened to be open when the file was saved.
     *
     * @param Spreadsheet $spreadsheet the loaded workbook to choose the worksheet from
     * @return Worksheet the first visible worksheet, or the active one if every worksheet is hidden
     */
    private function firstVisibleSheet(Spreadsheet $spreadsheet): Worksheet
    {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            if ($sheet->getSheetState() === Worksheet::SHEETSTATE_VISIBLE) {
                return $sheet;
            }
        }
        return $spreadsheet->getActiveSheet();
    }

    /**
     * Replaces the text of every formula in the rows with the result the spreadsheet program stored
     * for it when it saved the file. Nothing is calculated here.
     *
     * @param Worksheet $sheet the worksheet the rows were read from
     * @param array<int,array<int,mixed>> $rows the cell values of the worksheet, with formulas as their text
     * @return array<int,array<int,mixed>> the rows with each formula replaced by its stored result
     * @throws InvalidArgumentException if a formula has no stored result
     */
    private function storedFormulaResults(Worksheet $sheet, array $rows): array
    {
        foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            if ($cell->getDataType() !== DataType::TYPE_FORMULA) {
                continue;
            }

            $result = $cell->getOldCalculatedValue();
            if ($result === null) {
                // Excel, LibreOffice and Google Sheets always store the result. A file written by a
                // program that does not would otherwise import the formula text without notice.
                throw new InvalidArgumentException(
                    'The cell ' . $coordinate . ' of the worksheet "' . $sheet->getTitle() . '" contains a formula'
                    . ' without a stored result. Open the file in a spreadsheet program and save it again.'
                );
            }

            [$column, $row] = Coordinate::indexesFromString($coordinate);
            $rows[$row - 1][$column - 1] = $result;
        }

        return $rows;
    }

    /**
     * The column titles of the first row, for a wizard that has to offer them.
     *
     * @param array<int,array<int,mixed>> $rows
     * @return array<int,string>
     */
    public static function headers(array $rows): array
    {
        $headers = array();
        foreach ($rows[0] ?? array() as $index => $header) {
            $headers[(int) $index] = trim((string) $header);
        }
        return $headers;
    }

    /**
     * The fields the headings of a file name by themselves, as FIELD => column index.
     *
     * Only suggestions: nothing is validated, so a file that misses a required column or names
     * two member identifiers still gets every column pre-assigned that was recognised.
     *
     * A header is a suggestion, not an instruction, so one naming a field this actor may not use is
     * passed over rather than turned into a refusal. A member exporting their own attendance from a
     * course provider very plausibly gets a file with their name in it, and refusing the whole file
     * over a column that would have been ignored anyway helps nobody. An assignment made by hand
     * still fails in resolveMapping() - there the operator asked for something they may not have.
     *
     * @param array<int,array<int,mixed>> $rows The rows of the file, the header row first.
     * @param bool $firstRowHeader Whether the first row holds the column headings; without one
     *        nothing can be suggested.
     * @param bool $mayAssignMembers Whether the caller may map the fields of isRestrictedField().
     * @return array<string,int>
     */
    public static function suggestMapping(array $rows, bool $firstRowHeader, bool $mayAssignMembers): array
    {
        if (!$firstRowHeader) {
            return array();
        }

        $headers = array();
        foreach (self::headers($rows) as $index => $header) {
            if ($header !== '') {
                $headers[$header] = $index;
            }
        }

        $suggested = array();
        foreach ($headers as $header => $index) {
            $field = self::canonicalField((string) $header);
            if ($field === null || (!$mayAssignMembers && self::isRestrictedField($field))) {
                continue;
            }
            $suggested[$field] ??= $index;
        }
        return $suggested;
    }

    /**
     * Resolve FIELD=COLUMN assignments into FIELD => column index.
     *
     * FIELD is one of the fixed names, or `credit_<REQUIREMENT>` / `period_<REQUIREMENT>` where
     * REQUIREMENT is a requirement type's short name or id. COLUMN is a zero-based index or, with a
     * header row, a column title. A header that spells a field name maps itself, so a file exported
     * for this import needs no assignments at all; an explicit assignment overrides the header.
     *
     * @param array<int,array<int,mixed>> $rows The rows of the file, the header row first if there is one.
     * @param array<string,string> $assignments FIELD => COLUMN assignments made by the operator.
     * @param bool $firstRowHeader Whether the first row holds the column headings.
     * @param bool $mayAssignMembers whether the caller may map the fields of isRestrictedField().
     *        A header naming one is passed over when they may not; an explicit assignment to one
     *        is refused, because there the operator asked for something they do not have.
     * @param bool $useHeaders Whether headings that spell a field name are added to the assignments.
     *        The web wizard passes false: its form already offered them as suggestions, and a field
     *        the operator set to "not used" must stay unused.
     * @return array<string,int>
     * @throws Exception|InvalidArgumentException
     */
    public function resolveMapping(
        array $rows,
        array $assignments = array(),
        bool $firstRowHeader = true,
        bool $mayAssignMembers = true,
        bool $useHeaders = true
    ): array {
        if (count($rows) === 0) {
            throw new InvalidArgumentException('The import file contains no rows.');
        }

        $headers = array();
        if ($firstRowHeader) {
            foreach (self::headers($rows) as $index => $header) {
                if ($header !== '') {
                    $headers[$header] = $index;
                }
            }
            if ($useHeaders) {
                foreach (self::suggestMapping($rows, true, $mayAssignMembers) as $field => $index) {
                    $assignments[$field] ??= (string) $index;
                }
            }
        }

        $mapping = array();
        foreach ($assignments as $field => $column) {
            if ((string) $column === '') {
                continue;
            }
            if (!$mayAssignMembers && self::isRestrictedField((string) $field)) {
                // §12 assigns a normal user's rows server-side, and only an administrator may set a
                // status; both would be refused per row further down, which for a whole file is a
                // worse answer than one that names the column.
                throw new Exception('SYS_NO_RIGHTS');
            }
            if (self::canonicalField((string) $field) !== $field) {
                throw new InvalidArgumentException(
                    'Unknown import field "' . $field . '". Use one of ' . implode(', ', self::ACTIVITY_FIELDS)
                    . ', ' . implode(', ', self::MEMBER_FIELDS) . ', first_name, profile_ followed by the'
                    . ' internal name of a profile field, or credit_/period_ followed by a requirement'
                    . ' short name.'
                );
            }

            if (ctype_digit((string) $column)) {
                $columnIndex = (int) $column;
            } elseif ($firstRowHeader && array_key_exists((string) $column, $headers)) {
                $columnIndex = $headers[(string) $column];
            } else {
                throw new InvalidArgumentException(
                    'The import column "' . $column . '" for field "' . $field . '" was not found.'
                );
            }

            if (!array_key_exists($columnIndex, $rows[0])) {
                throw new InvalidArgumentException(
                    'The import column index ' . $columnIndex . ' is outside the input data.'
                );
            }
            $mapping[$field] = $columnIndex;
        }

        return $this->validateMapping($mapping);
    }

    /**
     * Validate every row and report what an import would do, without writing anything.
     *
     * @param array<int,array<int,mixed>> $rows
     * @param array<string,int> $mapping
     * @param array{firstRowHeader?:bool,duplicates?:string,userId?:int,tolerantNames?:bool,
     *     memberOverrides?:array<int,int>} $options memberOverrides assigns a member to a row number
     * @return array{summary:array<string,int>,rows:array<int,array<string,mixed>>}
     * @throws Exception|InvalidArgumentException
     */
    public function analyse(array $rows, array $mapping, array $options = array()): array
    {
        return $this->run($rows, $mapping, $options, false);
    }

    /**
     * The rows of a report that failed, as a sheet to correct and import again: the heading row
     * and the cells of each failed row as the file had them, each with the row number in the file
     * and what went wrong added at the end.
     *
     * @param array{rows:array<int,array<string,mixed>>,header?:array<int,string>} $result the report
     *     of analyse() or import()
     * @param string $rowHeading the heading of the column with the row number in the file
     * @param string $problemHeading the heading of the column with what went wrong
     * @return array<int,array<int,string>> the rows of the sheet, the heading row first
     */
    public static function problemSheet(array $result, string $rowHeading, string $problemHeading): array
    {
        $failed = array_values(array_filter(
            $result['rows'],
            static fn(array $row): bool => ($row['status'] ?? '') === 'error'
        ));
        $width = count($result['header'] ?? array());
        foreach ($failed as $row) {
            $width = max($width, count($row['cells'] ?? array()));
        }

        $sheet = array();
        $pad = static fn(array $cells): array => array_pad(array_map('strval', array_values($cells)), $width, '');
        $sheet[] = array_merge($pad($result['header'] ?? array()), array($rowHeading, $problemHeading));
        foreach ($failed as $row) {
            $sheet[] = array_merge(
                $pad($row['cells'] ?? array()),
                array((string) $row['row'], implode(' ', $row['messages']))
            );
        }
        return $sheet;
    }

    /**
     * The members an administrator may assign by hand to each row that failed on its member: those
     * a similar name suggests, those who share the row's name, and those the other member columns
     * of the row name.
     *
     * @param array{rows:array<int,array<string,mixed>>} $result the report of analyse()
     * @return array<int,array<int,array<string,mixed>>> per row number, the members as
     *     describeMembers() describes them, without repeats
     */
    public static function memberOffers(array $result): array
    {
        $offers = array();
        foreach ($result['rows'] as $row) {
            $problem = $row['problem'] ?? null;
            if (($row['status'] ?? '') !== 'error' || !is_array($problem)) {
                continue;
            }
            $members = array_merge(
                array_column($problem['others'] ?? array(), 'member'),
                array_column($problem['columns'] ?? array(), 'member'),
                $problem['candidates'] ?? array(),
                $problem['suggestions'] ?? array()
            );
            foreach ($members as $member) {
                if (is_array($member)) {
                    $offers[(int) $row['row']][(int) $member['id']] = $member;
                }
            }
        }
        return array_map('array_values', $offers);
    }

    /**
     * Import the rows. Each row is one transaction: the activity and all of its credits land
     * together or not at all, and a row that fails leaves the rows before it standing.
     *
     * @param array<int,array<int,mixed>> $rows
     * @param array<string,int> $mapping
     * @param array{firstRowHeader?:bool,duplicates?:string,userId?:int,tolerantNames?:bool,
     *     memberOverrides?:array<int,int>} $options memberOverrides assigns a member to a row number
     * @return array{summary:array<string,int>,rows:array<int,array<string,mixed>>}
     * @throws Exception|InvalidArgumentException
     */
    public function import(array $rows, array $mapping, array $options = array()): array
    {
        return $this->run($rows, $mapping, $options, true);
    }

    /**
     * @param array<int,array<int,mixed>> $rows
     * @param array<string,int> $mapping
     * @param array<string,mixed> $options
     * @return array{summary:array<string,int>,rows:array<int,array<string,mixed>>}
     * @throws Exception|InvalidArgumentException
     */
    private function run(array $rows, array $mapping, array $options, bool $write): array
    {
        global $gCurrentUser;

        if (!RequirementsPlugin::isUsableByCurrentUser()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $mapping = $this->validateMapping($mapping);
        $policy = (string) ($options['duplicates'] ?? '');
        if (!in_array($policy, self::DUPLICATE_POLICIES, true)) {
            // REQ-DEC-008 leaves this without a default on purpose. Whether a second copy of an
            // activity is a correction or a real second attendance is not an importer's decision.
            throw new InvalidArgumentException(
                'The duplicate policy must be given explicitly as one of: '
                . implode(', ', self::DUPLICATE_POLICIES) . '.'
            );
        }

        $admin = Component::isAdministrable(RequirementsPlugin::ID);
        if (!$admin) {
            // §12: a normal user's rows are assigned server-side, never from the file.
            // resolveMapping() has already passed over these columns, so a mapping that still
            // carries one was built by hand rather than by the wizard - this is the backstop for
            // that, not the message an operator is meant to meet.
            $targetUserId = (int) $gCurrentUser->getValue('usr_id');
            if ($this->mappedMemberField($mapping) !== null || isset($mapping['status'])) {
                throw new Exception('SYS_NO_RIGHTS');
            }
        } else {
            $targetUserId = isset($options['userId']) ? (int) $options['userId'] : null;
            $memberColumn = $this->mappedMemberField($mapping);

            if ($targetUserId === null && $memberColumn === null) {
                throw new InvalidArgumentException(
                    'The import needs a member: map one of ' . implode(', ', self::MEMBER_FIELDS) . ', a profile field'
                    . ' or name the member the whole file belongs to.'
                );
            }
            if ($targetUserId !== null && $memberColumn !== null) {
                // Naming a member for the whole file is the alternative to a column that names one
                // per row, not an addition to it. With both, one of the two answers would be
                // silently ignored - and which one is exactly what nobody would think to check.
                throw new InvalidArgumentException(
                    'The member was given for the whole file and by the "' . $memberColumn
                    . '" column; use one or the other.'
                );
            }
        }

        $firstRowHeader = (bool) ($options['firstRowHeader'] ?? true);
        $this->tolerantNames = (bool) ($options['tolerantNames'] ?? true);
        $this->identifierFields = array();
        foreach (array_keys($mapping) as $field) {
            $fieldId = str_starts_with($field, self::PROFILE_FIELD_PREFIX) ? self::profileFieldId($field) : 0;
            if ($fieldId > 0) {
                $this->identifierFields[$fieldId] = (string) $GLOBALS['gProfileFields']->getPropertyById($fieldId, 'usf_name');
            }
        }
        // The members an administrator assigned to rows by hand on the preview page, by row number.
        $assigned = $admin ? array_map('intval', (array) ($options['memberOverrides'] ?? array())) : array();
        // The certificate files of an archive upload, as their path in the archive => the unpacked
        // file; null when the file came on its own and the certificates cannot be attached.
        $archive = $options['archive'] ?? null;
        $fileService = new ActivityFileService($this->db);
        $result = array(
            'summary' => array('rows' => 0, 'create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0, 'credits' => 0),
            'rows' => array(),
            // The heading row, which the download of the rows with errors starts with.
            'header' => $firstRowHeader && isset($rows[0]) ? array_map('strval', $rows[0]) : array()
        );

        for ($index = $firstRowHeader ? 1 : 0, $count = count($rows); $index < $count; ++$index) {
            $row = $rows[$index];
            if ($this->isBlankRow($row)) {
                continue;
            }
            ++$result['summary']['rows'];

            // A row that fails is still shown with the member, title and date the file gives, so the
            // import page can say which activity of whom it is about.
            $report = array(
                'row' => $index + 1,
                'status' => 'create',
                'member' => $admin ? $this->rawMemberLabel($row, $mapping) : '',
                'title' => isset($mapping['title']) ? $this->cell($row, $mapping['title']) : '',
                'begin' => isset($mapping['begin_date']) ? $this->rawDate($this->cell($row, $mapping['begin_date'])) : '',
                'memberChecked' => false,
                'credits' => array(),
                'duplicates' => array(),
                'certificates' => array(),
                'messages' => array()
            );

            try {
                $resolved = $this->resolveRow(
                    $row,
                    $mapping,
                    $targetUserId,
                    $policy,
                    $admin,
                    $archive,
                    $assigned[$index + 1] ?? null
                );
                $report['member'] = $resolved['memberName'];
                $report['memberChecked'] = $resolved['memberChecked'];
                $report['title'] = (string) $resolved['values']['rqa_title'];
                $report['begin'] = (string) $resolved['values']['rqa_begin_date'];
                $report['credits'] = $resolved['credits'];
                $report['duplicates'] = $resolved['duplicates'];
                $report['certificates'] = array_column($resolved['certificates'], 'name');
                $report['messages'] = $resolved['messages'];
                $report['status'] = $resolved['skip'] ? 'skip' : ($resolved['update'] !== null ? 'update' : 'create');

                if ($write && !$resolved['skip']) {
                    $report['uuid'] = $this->persist($resolved);
                    $report['status'] = $resolved['update'] !== null ? 'updated' : 'imported';

                    // The certificates follow the committed row, as they follow the save of the
                    // activity form: a file refused now - the preview checked them all, so only a
                    // quota or an inspection listener can - is reported without losing the activity.
                    if ($resolved['certificates'] !== array()) {
                        $activity = new Activity($this->db);
                        $activity->readDataByUuid($report['uuid']);
                        foreach ($resolved['certificates'] as $certificate) {
                            try {
                                $fileService->add($activity, array(
                                    'name' => $certificate['name'],
                                    'tmp_name' => $certificate['path'],
                                    'size' => (int) filesize($certificate['path']),
                                    'error' => UPLOAD_ERR_OK
                                ));
                            } catch (Throwable $fileException) {
                                $report['messages'][] = $certificate['name'] . ': ' . $fileException->getMessage();
                            }
                        }
                    }
                }
            } catch (Throwable $exception) {
                $report['status'] = 'error';
                $report['messages'][] = $exception->getMessage();
                if ($exception instanceof ImportRowException) {
                    $report['problem'] = array('kind' => $exception->getKind()) + $exception->getDetails();
                }
                $report['cells'] = array_map('strval', $row);
            }

            if ($report['status'] === 'error') {
                ++$result['summary']['error'];
            } elseif ($report['status'] === 'skip') {
                ++$result['summary']['skip'];
            } else {
                ++$result['summary'][in_array($report['status'], array('update', 'updated'), true) ? 'update' : 'create'];
                $result['summary']['credits'] += count($report['credits']);
            }
            $result['rows'][] = $report;
        }

        return $result;
    }

    /**
     * One row turned into the values a save would be given, with everything it refers to resolved.
     *
     * Nothing here writes, and nothing here constructs an `Activity`: `Entity::setValue()` coerces,
     * so a date validated only after it reached an entity has already become something else. The
     * values leave this method in the shape `ActivityService::save()` expects and are checked again
     * there - this is the preview's copy of the answer, not a replacement for the real gate.
     *
     * @param array<int,mixed> $row the cell values of the row
     * @param array<string,int> $mapping the column index of each mapped field
     * @param int|null $targetUserId the member every row belongs to, or null to read it from the row
     * @param string $policy what a repeated row does: one of DUPLICATE_POLICIES
     * @param bool $admin whether the importing user may import the activities of other members
     * @param array<string,string>|null $archive the certificate files of an archive upload
     * @param int|null $assignedUserId the member an administrator assigned to this row by hand, which
     *     replaces the member columns of the row
     * @return array{values:array<string,mixed>,userId:?int,memberName:string,memberChecked:bool,
     *               credits:array<int,array<string,mixed>>,duplicates:array<int,string>,
     *               skip:bool,update:?string,messages:array<int,string>}
     *     update is the UUID of the existing activity the row updates, or null; memberChecked says
     *     the member was not found by exactly the name or value the row gives, and should be checked
     * @throws Exception|InvalidArgumentException
     */
    private function resolveRow(
        array $row,
        array $mapping,
        ?int $targetUserId,
        string $policy,
        bool $admin,
        ?array $archive = null,
        ?int $assignedUserId = null
    ): array {
        $messages = array();

        $values = array();
        foreach (self::TEXT_COLUMNS as $field => $column) {
            if (isset($mapping[$field])) {
                $values[$column] = $this->cell($row, $mapping[$field]);
            }
        }

        $title = trim((string) ($values['rqa_title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('The row has no activity title.');
        }
        $values['rqa_title'] = $title;

        foreach (array(
            'begin_date' => 'rqa_begin_date',
            'end_date' => 'rqa_end_date',
            'certificate_date' => 'rqa_certificate_date'
        ) as $field => $column) {
            if (isset($mapping[$field])) {
                $values[$column] = $this->parseDate($this->cell($row, $mapping[$field]), $field);
            }
        }
        if (($values['rqa_begin_date'] ?? null) === null) {
            throw new InvalidArgumentException('The row has no begin date.');
        }

        // The member is resolved once the date is known: of several members of the same name, the
        // one who belonged to the organization when the activity took place may be the only one.
        $userId = $targetUserId;
        $memberName = '';
        $memberMessages = array();
        if ($admin && $assignedUserId !== null) {
            $names = $this->namedMembers();
            if (!isset($names[$assignedUserId])) {
                throw new InvalidArgumentException('The member assigned to this row is no member of this organization.');
            }
            $userId = $assignedUserId;
            $memberName = trim($names[$assignedUserId][1] . ', ' . $names[$assignedUserId][0]);
            $memberMessages[] = 'The member was assigned to this row by hand.';
            $messages[] = $memberMessages[0];
        } elseif ($admin && $this->mappedMemberField($mapping) !== null) {
            [$userId, $memberName, $memberMessages] = $this->resolveMember(
                $row,
                $mapping,
                (string) $values['rqa_begin_date']
            );
            array_push($messages, ...$memberMessages);
        }
        if ($admin && $userId !== null) {
            // The same rule as ActivityService::save(), so the preview gives the answer the write
            // will: a member now, or one on the day the activity began.
            $this->assertMember(
                $userId,
                $memberName !== '' ? $memberName : (string) $userId,
                (string) $values['rqa_begin_date']
            );
        }

        foreach (array('begin_time' => 'rqa_begin_time', 'end_time' => 'rqa_end_time') as $field => $column) {
            if (isset($mapping[$field])) {
                $values[$column] = $this->parseTime($this->cell($row, $mapping[$field]), $field);
            }
        }

        if (isset($mapping['attendance'])) {
            $attendance = $this->cell($row, $mapping['attendance']);
            $values['rqa_attendance'] = $attendance === '' ? null : $this->parseNumber($attendance, 'attendance');
        }
        if (isset($mapping['provider'])) {
            $values['rqa_provider_id'] = $this->resolveProvider($this->cell($row, $mapping['provider']));
        }
        if (isset($mapping['status'])) {
            $status = strtolower($this->cell($row, $mapping['status']));
            if ($status !== '') {
                if (!in_array($status, ActivityService::STATUSES, true)) {
                    throw new InvalidArgumentException(
                        'The status "' . $status . '" is not one of '
                        . implode(', ', ActivityService::STATUSES) . '.'
                    );
                }
                $values['rqa_status'] = $status;
            }
        }

        $sourceKey = isset($mapping['source_key']) ? $this->cell($row, $mapping['source_key']) : '';
        $values['rqa_source_key'] = $sourceKey === '' ? null : $sourceKey;

        $credits = $this->resolveCredits(
            $row,
            $mapping,
            (string) $values['rqa_begin_date'],
            $userId ?? (int) $GLOBALS['gCurrentUser']->getValue('usr_id'),
            $messages
        );

        $certificates = array();
        if (isset($mapping['certificates'])) {
            [$certificates, $certificateMessages] = $this->resolveCertificates(
                $this->cell($row, $mapping['certificates']),
                $archive
            );
            array_push($messages, ...$certificateMessages);
        }

        // A row may overrule the import-level answer, which is what makes a preview worth reading:
        // a reviewer who finds one genuine repeat among fifty corrections marks that one row.
        if (isset($mapping['duplicate'])) {
            $rowPolicy = strtolower($this->cell($row, $mapping['duplicate']));
            if ($rowPolicy !== '') {
                if (!in_array($rowPolicy, self::DUPLICATE_POLICIES, true)) {
                    throw new InvalidArgumentException(
                        'The duplicate column must be empty or one of: '
                        . implode(', ', self::DUPLICATE_POLICIES) . '.'
                    );
                }
                $policy = $rowPolicy;
            }
        }

        $duplicates = $userId === null
            ? array()
            : $this->findDuplicates($userId, $title, (string) $values['rqa_begin_date'], $sourceKey);
        $skip = false;
        $update = null;
        if ($duplicates !== array()) {
            $skip = $policy === 'skip';
            $messages[] = $sourceKey === ''
                ? 'An activity with the same title and begin date already exists for this member ('
                    . count($duplicates) . ').'
                : 'An activity with the source key "' . $sourceKey . '" already exists ('
                    . count($duplicates) . ').';
            if ($policy === 'update') {
                [$update, $values, $certificates] = $this->prepareUpdate(
                    $duplicates,
                    $userId,
                    $values,
                    $certificates,
                    $messages
                );
            }
        }

        return array(
            'values' => $values,
            'userId' => $userId,
            'memberName' => $memberName,
            'memberChecked' => $memberMessages !== array(),
            'credits' => $credits,
            'certificates' => $certificates,
            'duplicates' => $duplicates,
            'skip' => $skip,
            'update' => $update,
            'messages' => $messages
        );
    }

    /**
     * Check that a row may update the existing activity it repeats, and narrow what it writes to
     * what the row actually says.
     *
     * Only one existing activity can be updated: with several candidates the row cannot tell which
     * one it means, and picking one would be the guess REQ-DEC-008 rules out. The importing user
     * must be allowed to edit that activity, exactly as on the activity form. A source key is matched
     * across all members, but an update never moves an activity to another member, so an activity of
     * another member than the one the row names is not updated either.
     *
     * An empty cell leaves the field of the existing activity as it is, like an empty credit cell
     * leaves the credit: a list that has no end date for a row does not mean the end date is gone.
     * A certificate the activity already has under the same name is not attached a second time.
     *
     * @param array<int,string> $duplicates UUIDs of the existing activities the row repeats
     * @param int $userId ID of the member the row is assigned to
     * @param array<string,mixed> $values the activity values the row resolved to
     * @param array<int,array{name:string,path:string}> $certificates the certificate files the row names
     * @param array<int,string> $messages the row's messages, which a left-out certificate is added to
     * @return array{0:string,1:array<string,mixed>,2:array<int,array{name:string,path:string}>} the UUID of
     *     the activity to update, the values to write and the certificates to attach
     * @throws Exception|InvalidArgumentException if the row matches several activities, one of another member or one that may not be changed
     */
    private function prepareUpdate(
        array $duplicates,
        int $userId,
        array $values,
        array $certificates,
        array &$messages
    ): array {
        if (count($duplicates) > 1) {
            throw new InvalidArgumentException(
                'The row matches ' . count($duplicates) . ' existing activities, so it is not clear which one to update.'
            );
        }

        $activity = new Activity($this->db);
        $activity->readDataByUuid($duplicates[0]);
        if ((int) $activity->getValue('rqa_user_id') !== $userId) {
            throw new InvalidArgumentException(
                'The source key belongs to an activity of another member, so it is not updated.'
            );
        }
        if (!$activity->isEditable()) {
            throw new InvalidArgumentException('The existing activity may not be changed.');
        }

        $values = array_filter(
            $values,
            static fn(mixed $value, string $column): bool => $column !== 'rqa_source_key' && $value !== null && $value !== '',
            ARRAY_FILTER_USE_BOTH
        );

        if ($certificates !== array() && ActivityFileService::isEnabled()) {
            $attached = array_map(
                'strtolower',
                array_column(
                    (new ActivityFileService($this->db))->listForActivities(array((int) $activity->getValue('rqa_id')))
                        [(int) $activity->getValue('rqa_id')] ?? array(),
                    'raf_name'
                )
            );
            $certificates = array_values(array_filter(
                $certificates,
                static function (array $certificate) use ($attached, &$messages): bool {
                    if (in_array(strtolower($certificate['name']), $attached, true)) {
                        $messages[] = $certificate['name'] . ': the activity already has this certificate.';
                        return false;
                    }
                    return true;
                }
            ));
        }

        $messages[] = 'The existing activity is updated with the values of this row.';

        return array($duplicates[0], $values, $certificates);
    }

    /**
     * Write one resolved row: the activity and every credit of it, in one transaction. The activity
     * is a new one, or the existing one the row updates; an update changes the credits the row names
     * and leaves the other credits of the activity as they are.
     *
     * The writes go through `ActivityService`, so the permission checks, the date validation and the
     * changelog entries are the ones the activity form produces. The transaction around them has the
     * same shape as `saveWithCredits()`; it is repeated rather than reused because the periods here
     * are already resolved dates rather than the raw values of a period control.
     *
     * @param array<string,mixed> $resolved the row as resolveRow() returned it
     * @return string the UUID of the written activity
     * @throws Exception
     */
    private function persist(array $resolved): string
    {
        $service = new ActivityService($this->db);
        $activity = new Activity($this->db);

        if (($resolved['update'] ?? null) !== null) {
            // An update writes into the activity the row repeats; save() checks again that the user
            // may edit it.
            $activity->readDataByUuid((string) $resolved['update']);
        } elseif (($resolved['values']['rqa_source_key'] ?? null) !== null) {
            // The source key is the import's own bookkeeping rather than something a member may edit,
            // so ActivityService::save() does not accept it. Setting it on the record beforehand lets
            // that one save() write it, instead of a second save producing a second changelog entry
            // for what is one creation.
            $activity->setValue('rqa_source_key', $resolved['values']['rqa_source_key']);
        }

        $this->db->startTransaction();
        try {
            $service->save($activity, $resolved['values'], $resolved['userId']);

            // The credits are checked together once all of them are written: a column of a part
            // may come before the one of its parent.
            $service->withinCreditBatch($activity, function () use ($service, $activity, $resolved): void {
                foreach ($resolved['credits'] as $credit) {
                    $service->syncCredit(
                        $activity,
                        new RequirementType($this->db, (int) $credit['typeId']),
                        (string) $credit['period'],
                        (float) $credit['claimed'],
                        null
                    );
                }
            });
            $this->db->endTransaction();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }

        return (string) $activity->getValue('rqa_uuid');
    }

    /**
     * The credited-period contributions of one row.
     *
     * A `credit_X` column with no value contributes nothing - a file that carries a column per
     * requirement is the normal case, and an empty cell there means "not this one", not zero. The
     * matching `period_X` column is optional; without it the contribution is credited to the period
     * the activity falls in, which is what the activity form defaults to.
     *
     * A requirement is looked for among the organization's and the member's own. A file exported by
     * one member carries columns for their own requirements, which another member does not have:
     * those credits are left out with a message on the row rather than failing the activity.
     *
     * @param array<int,mixed> $row
     * @param array<string,int> $mapping
     * @param array<int,string> $messages the row's messages, which a left-out credit is added to
     * @return array<int,array{typeId:int,requirement:string,label:string,period:string,periodLabel:string,
     *     claimed:float}> label is the requirement's short name, or its name where it has none;
     *     periodLabel is the credited period as the activity form shows it ("2026", "2026 Q2", ...)
     * @throws Exception|InvalidArgumentException
     */
    private function resolveCredits(array $row, array $mapping, string $beginDate, int $userId, array &$messages): array
    {
        $credits = array();
        foreach ($mapping as $field => $columnIndex) {
            if (!str_starts_with($field, 'credit_')) {
                continue;
            }
            $reference = substr($field, strlen('credit_'));
            $raw = $this->cell($row, $columnIndex);
            if ($raw === '') {
                continue;
            }

            $type = $this->requirementByReference($reference, $userId);
            if ($type === null) {
                $messages[] = 'This member has no requirement "' . $reference . '"; its credits are not imported.';
                continue;
            }
            $claimed = $this->parseNumber($raw, $field);
            if ($claimed < 0.0) {
                throw new InvalidArgumentException('The credits in "' . $field . '" are negative.');
            }

            $period = $beginDate;
            if (isset($mapping['period_' . $reference])) {
                $rawPeriod = $this->cell($row, $mapping['period_' . $reference]);
                if ($rawPeriod !== '') {
                    $period = $this->parsePeriod($rawPeriod, $type, 'period_' . $reference);
                }
            }

            $typeId = (int) $type['rqt_id'];
            if (isset($credits[$typeId])) {
                throw new InvalidArgumentException(
                    'The row credits the requirement "' . $type['rqt_name'] . '" twice.'
                );
            }
            $kind = FulfilmentService::periodControlKindFor(
                (string) $type['rqt_period_anchor'],
                (string) $type['rqt_period_unit']
            );
            $periodValue = FulfilmentService::periodControlValue($kind, $period);
            $credits[$typeId] = array(
                'typeId' => $typeId,
                'requirement' => (string) $type['rqt_name'],
                'label' => trim((string) $type['rqt_short_name']) !== ''
                    ? trim((string) $type['rqt_short_name']) : (string) $type['rqt_name'],
                'period' => $period,
                'periodLabel' => $periodValue['value'] === '' ? $period
                    : $periodValue['value'] . ($periodValue['quarter'] !== '' ? ' Q' . $periodValue['quarter'] : ''),
                'claimed' => $claimed
            );
        }

        return array_values($credits);
    }

    /**
     * The certificate files a row names, each found in the uploaded archive and checked the way an
     * upload is checked, so that the preview reports a missing or unacceptable file on its row.
     *
     * The cell lists files separated by semicolons or line breaks; a comma is a character file
     * names have. A row that names files without an archive to take them from, or while the
     * organization keeps no certificates, is still imported - it says so instead of failing,
     * because a spreadsheet exported with its certificate names is still a valid list of activities.
     *
     * @param array<string,string>|null $archive
     * @return array{0:array<int,array{name:string,path:string}>,1:array<int,string>} the files and
     *     the messages for the row
     * @throws Exception
     */
    private function resolveCertificates(string $cell, ?array $archive): array
    {
        global $gL10n;

        $names = array_values(array_filter(
            array_map('trim', preg_split('/[;\r\n]+/', $cell) ?: array()),
            static fn(string $name): bool => $name !== ''
        ));
        if ($names === array()) {
            return array(array(), array());
        }
        if (!ActivityFileService::isEnabled()) {
            return array(array(), array($gL10n->get('PLG_REQUIREMENTS_IMPORT_CERTIFICATES_DISABLED')));
        }
        if ($archive === null) {
            return array(array(), array($gL10n->get('PLG_REQUIREMENTS_IMPORT_CERTIFICATES_NO_ARCHIVE')));
        }

        $limit = (int) RequirementsPlugin::setting(ActivityFileService::SETTING_MAX_COUNT);
        if ($limit > 0 && count($names) > $limit) {
            throw new Exception('PLG_REQUIREMENTS_FILES_TOO_MANY', array($limit));
        }

        $fileService = new ActivityFileService($this->db);
        $certificates = array();
        foreach ($names as $name) {
            [$entry, $path] = ImportArchive::find($archive, $name);
            try {
                $fileService->assertAcceptable($path);
            } catch (Exception $exception) {
                throw new InvalidArgumentException($name . ': ' . $exception->getMessage());
            }
            $certificates[] = array('name' => basename($entry), 'path' => $path);
        }

        return array($certificates, array());
    }

    /**
     * Existing activities of this member that the row would repeat.
     *
     * With a source key the question is answered by the key alone: an import source that provides
     * one has said which record this is. Without one it is an exact match on title and begin date -
     * never a fuzzy one (REQ-DEC-008), so what comes back is a candidate a human decides about,
     * not a verdict.
     *
     * @return array<int,string> UUIDs of the matching activities
     * @throws Exception
     */
    private function findDuplicates(int $userId, string $title, string $beginDate, string $sourceKey): array
    {
        global $gCurrentOrgId;

        if ($sourceKey !== '') {
            $sql = 'SELECT rqa_uuid
                      FROM ' . RequirementsTables::activities() . '
                     WHERE rqa_org_id = ? AND rqa_source_key = ?';
            $params = array((int) $gCurrentOrgId, $sourceKey);
        } else {
            $sql = 'SELECT rqa_uuid
                      FROM ' . RequirementsTables::activities() . '
                     WHERE rqa_org_id = ? AND rqa_user_id = ? AND rqa_title = ? AND rqa_begin_date = ?';
            $params = array((int) $gCurrentOrgId, $userId, $title, $beginDate);
        }

        return array_map('strval', $this->db->queryPrepared($sql, $params)->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The member a row names, and the name to print for them.
     *
     * Every mapped identifier the row has a value for is looked up, and all of them must find the
     * same member. One that finds nobody, or a different member than another, makes the row an
     * error rather than letting the other identifier win: which of two contradicting columns is
     * right is not for the import to guess (REQ-DEC-008).
     *
     * @param array<int,mixed> $row the cell values of the row
     * @param array<string,int> $mapping the column index of each mapped field
     * @param string $beginDate begin date of the row's activity (Y-m-d), which decides between
     *     members of the same name
     * @return array{0:int,1:string,2:array<int,string>} the member's user id, the label the preview
     *     shows for them and the messages the lookup adds to the row
     * @throws Exception|InvalidArgumentException if the row names no member, an unknown one or several
     */
    private function resolveMember(array $row, array $mapping, string $beginDate): array
    {
        $fields = $this->mappedMemberFields($mapping);
        $found = array();
        $failures = array();
        foreach ($fields as $field) {
            // Every identifier is looked up, also after one has failed: what the others find is what
            // the import page offers for the row.
            try {
                $member = $this->memberByIdentifier($row, $mapping, $field, $beginDate);
            } catch (ImportRowException $exception) {
                $failures[$field] = $exception;
                continue;
            }
            if ($member !== null) {
                $found[$field] = $member;
            }
        }

        $messages = array();
        if ($failures !== array()) {
            $foundIds = array_values(array_unique(array_map(static fn(array $member): int => $member[0], $found)));
            // A name or value several members share is settled by another column that names one of
            // them - the member number of one of two namesakes, for example.
            $settled = count($foundIds) === 1;
            foreach ($failures as $exception) {
                $candidates = array_column($exception->getDetails()['candidates'] ?? array(), 'id');
                if ($exception->getKind() !== ImportRowException::MEMBER_AMBIGUOUS
                    || !in_array($foundIds[0] ?? 0, $candidates, true)) {
                    $settled = false;
                }
            }

            $first = reset($failures);
            if (!$settled) {
                if ($found === array()) {
                    throw $first;
                }
                $others = $this->foundColumns($found);
                throw new ImportRowException(
                    $first->getMessage() . ' ' . implode(' ', array_map(
                        static fn(array $column): string => $column['column'] . ' "' . $column['value'] . '" names '
                            . ($column['member']['name'] ?? '?') . '.',
                        $others
                    )),
                    $first->getKind(),
                    $first->getDetails() + array('others' => $others)
                );
            }
            foreach ($failures as $field => $exception) {
                $messages[] = 'Several members match "' . $exception->getDetails()['name'] . '"; '
                    . implode(', ', $this->memberColumnNames(array_keys($found))) . ' names one of them.';
            }
        }

        if (count($found) === 0) {
            throw new InvalidArgumentException(
                count($fields) === 1 && $fields[0] !== 'last_name'
                    ? 'The row has no value in the "' . $fields[0] . '" column.'
                    : 'The row names no member: ' . implode(', ', $this->memberColumnNames($fields)) . ' are empty.'
            );
        }

        $userIds = array_unique(array_map(static fn(array $member): int => $member[0], $found));
        if (count($userIds) > 1) {
            $columns = $this->foundColumns($found);
            throw new ImportRowException(
                'The columns of this row name different members: ' . implode(', ', array_map(
                    static fn(array $column): string => $column['column'] . ' "' . $column['value'] . '"',
                    $columns
                )) . '.',
                ImportRowException::MEMBER_CONFLICT,
                array('columns' => $columns)
            );
        }

        foreach ($found as $member) {
            array_push($messages, ...$member[2]);
        }

        // The name reads best in the preview; otherwise the most specific identifier is shown.
        $member = $found['last_name'] ?? reset($found);
        return array($member[0], $member[1], $messages);
    }

    /**
     * The member columns of a row that found a member, and whom each found, as the import page
     * shows them.
     *
     * @param array<string,array{0:int,1:string,2:array<int,string>}> $found per identifier, the
     *     member it found and the value that named them
     * @return array<int,array{column:string,value:string,member:?array<string,mixed>}>
     * @throws Exception
     */
    private function foundColumns(array $found): array
    {
        $members = $this->describeMembers(array_values(array_unique(array_map(
            static fn(array $member): int => $member[0],
            $found
        ))));
        $columns = array();
        foreach ($found as $field => $member) {
            $columns[] = array(
                'column' => $this->memberColumnNames(array($field))[0],
                'value' => $member[1],
                'member' => $members[$member[0]] ?? null
            );
        }
        return $columns;
    }

    /**
     * The member one identifier of a row names, or null when the row has no value for it.
     *
     * @param array<int,mixed> $row the cell values of the row
     * @param array<string,int> $mapping the column index of each mapped field
     * @param string $field the identifier to look up: one of MEMBER_FIELDS or a profile_ field
     * @param string $beginDate begin date of the row's activity (Y-m-d), which decides between
     *     members of the same name or profile value
     * @return array{0:int,1:string,2:array<int,string>}|null the member's user id, the value that
     *     named them and the messages that say how a member was found who was not matched exactly
     * @throws Exception|InvalidArgumentException if the value names no member or several
     */
    private function memberByIdentifier(array $row, array $mapping, string $field, string $beginDate): ?array
    {
        if ($field === 'last_name') {
            $first = $this->cell($row, $mapping['first_name']);
            $last = $this->cell($row, $mapping['last_name']);
            if ($first === '' && $last === '') {
                return null;
            }
            if ($first === '' || $last === '') {
                throw new InvalidArgumentException('The row has no first and last name.');
            }
            return $this->memberByName($first, $last, $beginDate);
        }

        $value = $this->cell($row, $mapping[$field]);
        if ($value === '') {
            return null;
        }
        if (str_starts_with($field, self::PROFILE_FIELD_PREFIX)) {
            return $this->memberByProfileField(self::profileFieldId($field), $field, $value, $beginDate);
        }

        $cacheKey = $field . chr(0) . $value;
        if (!array_key_exists($cacheKey, $this->memberCache)) {
            $column = match ($field) {
                'user_uuid' => 'usr_uuid',
                'user_login' => 'usr_login_name',
                default => 'usr_id'
            };
            $ids = $this->db->queryPrepared(
                'SELECT usr_id FROM ' . TBL_USERS . ' WHERE ' . $column . ' = ?',
                array($field === 'user_id' ? (int) $value : $value)
            )->fetchAll(PDO::FETCH_COLUMN);

            if (count($ids) > 1) {
                // Impossible on usr_id or usr_uuid; possible on a login name in a broken database.
                throw new InvalidArgumentException('The member "' . $value . '" is ambiguous.');
            }
            $this->memberCache[$cacheKey] = count($ids) === 1 ? (int) $ids[0] : null;
        }

        $userId = $this->memberCache[$cacheKey];
        if ($userId === null) {
            throw new InvalidArgumentException('The member "' . $value . '" was not found.');
        }

        return array($userId, $value, array());
    }

    /**
     * A date as the file gives it, written as Y-m-d if it can be read as a date - a spreadsheet's
     * date serial, too. Shown on a row that failed, which may have failed on this very value.
     *
     * @param string $raw the cell value
     */
    private function rawDate(string $raw): string
    {
        try {
            return $this->parseDate($raw, 'begin_date') ?? $raw;
        } catch (Throwable) {
            return $raw;
        }
    }

    /**
     * How a row names its member, as the file has it: the last and first name, or else the first
     * member identifier it has a value for. Shown on a row the member of which was not resolved.
     *
     * @param array<int,mixed> $row the cell values of the row
     * @param array<string,int> $mapping the column index of each mapped field
     */
    private function rawMemberLabel(array $row, array $mapping): string
    {
        if (isset($mapping['last_name'], $mapping['first_name'])) {
            $name = trim($this->cell($row, $mapping['last_name']) . ', ' . $this->cell($row, $mapping['first_name']), ', ');
            if ($name !== '') {
                return $name;
            }
        }
        foreach ($this->mappedMemberFields($mapping) as $field) {
            if ($field !== 'last_name' && $this->cell($row, $mapping[$field]) !== '') {
                return $this->cell($row, $mapping[$field]);
            }
        }
        return '';
    }

    /**
     * The column names of member identifiers as a message shows them, the name as its two halves.
     *
     * @param array<int,string> $fields identifiers from MEMBER_FIELDS or profile_ fields
     * @return array<int,string> one entry per identifier
     */
    private function memberColumnNames(array $fields): array
    {
        return array_map(
            static fn(string $field): string => $field === 'last_name' ? 'first_name/last_name' : $field,
            $fields
        );
    }

    /**
     * The one member of this organization whose profile field has exactly this value - a member
     * number, typically. As with a name, two members sharing the value are not resolved to one of
     * them by chance: only if exactly one of them is a member now or was one on the activity's date
     * is that one taken, and the row says so. Otherwise the row is an error - a member number that
     * is not unique is a data error the import must not paper over.
     *
     * @param int $fieldId ID of the profile field
     * @param string $field the identifier as the mapping names it, for the messages
     * @param string $value the value the row gives
     * @param string $beginDate begin date of the row's activity (Y-m-d)
     * @return array{0:int,1:string,2:array<int,string>} the member's user id, the value that named
     *     them and the messages that say how the member was chosen
     * @throws Exception|InvalidArgumentException
     */
    private function memberByProfileField(int $fieldId, string $field, string $value, string $beginDate): array
    {
        global $gCurrentOrgId;

        $cacheKey = 'profile' . chr(0) . $fieldId . chr(0) . $value;
        if (!array_key_exists($cacheKey, $this->memberCache)) {
            $this->memberCache[$cacheKey] = array_map('intval', $this->db->queryPrepared(
                'SELECT DISTINCT usr.usr_id
                   FROM ' . TBL_USERS . ' AS usr
             INNER JOIN ' . TBL_USER_DATA . ' AS usd
                     ON usd.usd_usr_id = usr.usr_id AND usd.usd_usf_id = ? AND usd.usd_value = ?
             INNER JOIN ' . TBL_MEMBERS . ' AS mem ON mem.mem_usr_id = usr.usr_id
             INNER JOIN ' . TBL_ROLES . ' AS rol ON rol.rol_id = mem.mem_rol_id
             INNER JOIN ' . TBL_CATEGORIES . ' AS cat
                     ON cat.cat_id = rol.rol_cat_id AND cat.cat_org_id = ?
                  WHERE usr.usr_valid = true',
                array($fieldId, $value, (int) $gCurrentOrgId)
            )->fetchAll(PDO::FETCH_COLUMN));
        }

        $candidates = $this->memberCache[$cacheKey];
        if ($candidates === array()) {
            throw new ImportRowException(
                'No member of this organization has "' . $value . '" in this profile field.',
                ImportRowException::MEMBER_NOT_FOUND,
                array('name' => $field . ' "' . $value . '"', 'suggestions' => array())
            );
        }
        $messages = array();
        $ids = $candidates;
        if (count($ids) > 1) {
            $ids = $this->membersOnDate($candidates, $beginDate);
            if (count($ids) !== 1) {
                throw new ImportRowException(
                    'Several members of this organization have "' . $value . '" in this profile field.',
                    ImportRowException::MEMBER_AMBIGUOUS,
                    array(
                        'name' => $field . ' "' . $value . '"',
                        'candidates' => array_values($this->describeMembers($candidates))
                    )
                );
            }
            $messages[] = 'Several members have "' . $value . '" in this profile field; only this one is a member'
                . ' or was one on ' . $beginDate . '.';
        }
        return array($ids[0], $value, $messages);
    }

    /**
     * The one member of this organization with this first and last name.
     *
     * Two members of the same name are not resolved to the first of them: §12 refuses to select an
     * ambiguous user silently, and a namesake is exactly the case where getting it wrong is
     * invisible afterwards. Only if exactly one of them is a member now or was one on the day the
     * activity began - not a member's old account from years ago, for example - is that one taken,
     * and the row says so.
     *
     * Members often register for an event with umlauts or accents written differently, or with only
     * one of their first names. A name that finds nobody exactly is therefore looked up again, unless
     * that was switched off: first for another spelling of the same names ("Juergen Mitterhuber" for
     * "Jürgen Mitterhuber"), then for a member whose first names include those of the file ("Lisa
     * Wanka" for "Lisa Maria Wanka"). The first step that finds anybody answers, and the row reports
     * how the member was found. An exact match always wins.
     *
     * Members who have left are found as well; whether the activity may be recorded for them is
     * decided by assertMember() with the activity's date.
     *
     * @param string $first the first name as the row gives it
     * @param string $last the last name as the row gives it
     * @param string $beginDate begin date of the row's activity (Y-m-d)
     * @return array{0:int,1:string,2:array<int,string>} the member's user id, the name the preview
     *     shows for them and the messages that say how a member was found who was not matched exactly
     * @throws Exception|InvalidArgumentException if no member or several members have this name
     */
    private function memberByName(string $first, string $last, string $beginDate): array
    {
        $cacheKey = 'name' . chr(0) . $first . chr(0) . $last . chr(0) . (int) $this->tolerantNames;
        if (!array_key_exists($cacheKey, $this->memberCache)) {
            $this->memberCache[$cacheKey] = $this->nameCandidates($first, $last);
        }
        [$candidates, $how] = $this->memberCache[$cacheKey];

        $name = $first . ' ' . $last;
        if ($candidates === array()) {
            throw new ImportRowException(
                'No member of this organization is called "' . $name . '".',
                ImportRowException::MEMBER_NOT_FOUND,
                array(
                    'name' => $name,
                    'suggestions' => array_values($this->describeMembers($this->similarMembers($first, $last)))
                )
            );
        }

        $messages = array();
        $ids = $candidates;
        if (count($ids) > 1) {
            $ids = $this->membersOnDate($candidates, $beginDate);
            if (count($ids) !== 1) {
                $members = $this->describeMembers($candidates);
                throw new ImportRowException(
                    ($how === null
                        ? 'Several members of this organization are called "' . $name . '"'
                        : 'The name "' . $name . '" matches several members of this organization')
                    . ': ' . implode('; ', array_column($members, 'name')) . '.',
                    ImportRowException::MEMBER_AMBIGUOUS,
                    array('name' => $name, 'candidates' => array_values($members))
                );
            }
            $messages[] = 'Several members are called "' . $name . '"; only this one is a member or was one on '
                . $beginDate . '.';
        }

        if ($how === null) {
            // An exact match is shown as the file has it, which is how the profile has it too.
            return array($ids[0], trim($last . ', ' . $first), $messages);
        }

        [$storedFirst, $storedLast] = $this->namedMembers()[$ids[0]];
        $messages[] = $how . ': "' . $name . '" in the file, "' . $storedFirst . ' ' . $storedLast
            . '" in the profile.';
        return array($ids[0], trim($storedLast . ', ' . $storedFirst), $messages);
    }

    /**
     * The members a name may mean: those who have it exactly, or else, if tolerant matching is on,
     * those of the first step of memberByTolerantName() that finds any.
     *
     * @param string $first the first name as the row gives it
     * @param string $last the last name as the row gives it
     * @return array{0:array<int,int>,1:?string} the user ids, and the sentence that says how they were
     *     found when they do not have the name exactly
     * @throws Exception
     */
    private function nameCandidates(string $first, string $last): array
    {
        global $gCurrentOrgId, $gProfileFields;

        $exact = $this->db->queryPrepared(
            'SELECT DISTINCT usr.usr_id
               FROM ' . TBL_USERS . ' AS usr
         INNER JOIN ' . TBL_USER_DATA . ' AS fn
                 ON fn.usd_usr_id = usr.usr_id AND fn.usd_usf_id = ? AND fn.usd_value = ?
         INNER JOIN ' . TBL_USER_DATA . ' AS ln
                 ON ln.usd_usr_id = usr.usr_id AND ln.usd_usf_id = ? AND ln.usd_value = ?
         INNER JOIN ' . TBL_MEMBERS . ' AS mem ON mem.mem_usr_id = usr.usr_id
         INNER JOIN ' . TBL_ROLES . ' AS rol ON rol.rol_id = mem.mem_rol_id
         INNER JOIN ' . TBL_CATEGORIES . ' AS cat
                 ON cat.cat_id = rol.rol_cat_id AND cat.cat_org_id = ?
              WHERE usr.usr_valid = true',
            array(
                (int) $gProfileFields->getProperty('FIRST_NAME', 'usf_id'),
                $first,
                (int) $gProfileFields->getProperty('LAST_NAME', 'usf_id'),
                $last,
                (int) $gCurrentOrgId
            )
        )->fetchAll(PDO::FETCH_COLUMN);

        if ($exact !== array()) {
            return array(array_map('intval', $exact), null);
        }
        return $this->tolerantNames ? $this->memberByTolerantName($first, $last) : array(array(), null);
    }

    /**
     * Of several members, those who are members of this organization now or were members on a day.
     *
     * @param array<int,int> $userIds the user ids to check
     * @param string $date the day the activity began (Y-m-d)
     * @return array<int,int> the user ids that pass, in their order
     * @throws Exception
     */
    private function membersOnDate(array $userIds, string $date): array
    {
        return array_values(array_filter(
            $userIds,
            fn(int $userId): bool => $this->mayRecordActivityFor($userId, $date)
        ));
    }

    /**
     * Whether an activity of the member on this day may be recorded, as ActivityService answers it,
     * read once per member and day.
     *
     * @param int $userId ID of the member
     * @param string $beginDate begin date of the activity (Y-m-d)
     * @throws Exception
     */
    private function mayRecordActivityFor(int $userId, string $beginDate): bool
    {
        $cacheKey = 'member' . chr(0) . $userId . chr(0) . $beginDate;
        if (!array_key_exists($cacheKey, $this->memberCache)) {
            $this->memberCache[$cacheKey] = (new ActivityService($this->db))->mayRecordActivityFor($userId, $beginDate);
        }
        return $this->memberCache[$cacheKey];
    }

    /**
     * Members of this organization whose names resemble a name no member has, for the import page
     * to suggest: first and last name swapped, the same first name with a last name that differs in
     * a letter or two or has a part more or less, or the same last name. At most five, the closest
     * first.
     *
     * @param string $first the first name as the row gives it
     * @param string $last the last name as the row gives it
     * @return array<int,int> the user ids
     * @throws Exception
     */
    private function similarMembers(string $first, string $last): array
    {
        $plain = static fn(string $name): string => self::withoutAccents(mb_strtolower(trim($name)));
        $scores = array();
        foreach ($this->namedMembers() as $userId => [$storedFirst, $storedLast]) {
            $sameFirst = self::namesMatch($first, $storedFirst) || self::firstNamesMatch($first, $storedFirst)
                || self::firstNamesMatch($storedFirst, $first);
            if (self::namesMatch($first, $storedLast) && self::namesMatch($last, $storedFirst)) {
                $scores[$userId] = 0;
            } elseif ($sameFirst && (levenshtein($plain($last), $plain($storedLast)) <= 2
                    || self::firstNamesMatch($last, $storedLast) || self::firstNamesMatch($storedLast, $last))) {
                $scores[$userId] = 1;
            } elseif (self::namesMatch($last, $storedLast)) {
                $scores[$userId] = 2;
            }
        }
        asort($scores);
        return array_slice(array_keys($scores), 0, 5);
    }

    /**
     * What the import page shows of members it names in a problem: the name, the UUID for the
     * profile link, and when their membership in this organization began and last ended.
     *
     * @param array<int,int> $userIds the user ids
     * @return array<int,array{id:int,name:string,uuid:string,begin:string,end:string,identifiers:array<string,string>}>
     *     keyed by user id, in the order of $userIds; end is 9999-12-31 for a membership that has not
     *     ended; identifiers holds the values of the profile fields the mapping identifies members by
     * @throws Exception
     */
    private function describeMembers(array $userIds): array
    {
        global $gCurrentOrgId;

        if ($userIds === array()) {
            return array();
        }
        $statement = $this->db->queryPrepared(
            'SELECT usr.usr_id, usr.usr_uuid, MIN(mem.mem_begin) AS first_begin, MAX(mem.mem_end) AS last_end
               FROM ' . TBL_USERS . ' AS usr
         INNER JOIN ' . TBL_MEMBERS . ' AS mem ON mem.mem_usr_id = usr.usr_id
         INNER JOIN ' . TBL_ROLES . ' AS rol ON rol.rol_id = mem.mem_rol_id
         INNER JOIN ' . TBL_CATEGORIES . ' AS cat
                 ON cat.cat_id = rol.rol_cat_id AND cat.cat_org_id = ?
              WHERE usr.usr_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')
           GROUP BY usr.usr_id, usr.usr_uuid',
            array((int) $gCurrentOrgId, ...$userIds)
        );
        $rows = array();
        while ($row = $statement->fetch()) {
            $rows[(int) $row['usr_id']] = $row;
        }

        $names = $this->namedMembers();
        $members = array();
        foreach ($userIds as $userId) {
            if (!isset($rows[$userId])) {
                continue;
            }
            [$first, $last] = $names[$userId] ?? array('', '');
            $members[$userId] = array(
                'id' => $userId,
                'name' => trim($first . ' ' . $last),
                'uuid' => (string) $rows[$userId]['usr_uuid'],
                'begin' => (string) $rows[$userId]['first_begin'],
                'end' => (string) $rows[$userId]['last_end'],
                'identifiers' => array()
            );
        }

        // The values of the identifying profile fields - the member number of each, say - which is
        // what tells two members of the same name apart, and what a typo in the file is checked against.
        if ($this->identifierFields !== array() && $members !== array()) {
            $fieldIds = array_keys($this->identifierFields);
            $ids = array_keys($members);
            $statement = $this->db->queryPrepared(
                'SELECT usd_usr_id, usd_usf_id, usd_value
                   FROM ' . TBL_USER_DATA . '
                  WHERE usd_usf_id IN (' . implode(',', array_fill(0, count($fieldIds), '?')) . ')
                    AND usd_usr_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
                array(...$fieldIds, ...$ids)
            );
            while ($value = $statement->fetch()) {
                $members[(int) $value['usd_usr_id']]['identifiers'][$this->identifierFields[(int) $value['usd_usf_id']]]
                    = (string) $value['usd_value'];
            }
        }
        return $members;
    }

    /**
     * The members a name may mean that matched nobody exactly: first by another spelling of the
     * same names, then by only some of the first names. The first step that finds anybody answers.
     * See memberByName().
     *
     * @param string $first the first name as the row gives it
     * @param string $last the last name as the row gives it
     * @return array{0:array<int,int>,1:?string} the user ids, and the sentence that says how they were
     *     found; no ids and null if nobody matches
     * @throws Exception
     */
    private function memberByTolerantName(string $first, string $last): array
    {
        $members = $this->namedMembers();
        $steps = array(
            'The member was found by another spelling of the name' =>
                static fn(array $member): bool => self::namesMatch($last, $member[1])
                    && self::namesMatch($first, $member[0]),
            'The member was found by part of the first name' =>
                static fn(array $member): bool => self::namesMatch($last, $member[1])
                    && self::firstNamesMatch($first, $member[0])
        );

        foreach ($steps as $message => $matches) {
            $found = array_keys(array_filter($members, $matches));
            if ($found !== array()) {
                return array($found, $message);
            }
        }

        return array(array(), null);
    }

    /**
     * Every user who is or was a member of this organization, with their first and last name. Read
     * once per import, for the names that no member has exactly.
     *
     * @return array<int,array{0:string,1:string}> the first and last name of each user, keyed by user id
     * @throws Exception
     */
    private function namedMembers(): array
    {
        global $gCurrentOrgId, $gProfileFields;

        if (!array_key_exists('named', $this->memberCache)) {
            $members = array();
            $statement = $this->db->queryPrepared(
                'SELECT DISTINCT usr.usr_id, fn.usd_value AS first_name, ln.usd_value AS last_name
                   FROM ' . TBL_USERS . ' AS usr
             INNER JOIN ' . TBL_USER_DATA . ' AS fn
                     ON fn.usd_usr_id = usr.usr_id AND fn.usd_usf_id = ?
             INNER JOIN ' . TBL_USER_DATA . ' AS ln
                     ON ln.usd_usr_id = usr.usr_id AND ln.usd_usf_id = ?
             INNER JOIN ' . TBL_MEMBERS . ' AS mem ON mem.mem_usr_id = usr.usr_id
             INNER JOIN ' . TBL_ROLES . ' AS rol ON rol.rol_id = mem.mem_rol_id
             INNER JOIN ' . TBL_CATEGORIES . ' AS cat
                     ON cat.cat_id = rol.rol_cat_id AND cat.cat_org_id = ?
                  WHERE usr.usr_valid = true',
                array(
                    (int) $gProfileFields->getProperty('FIRST_NAME', 'usf_id'),
                    (int) $gProfileFields->getProperty('LAST_NAME', 'usf_id'),
                    (int) $gCurrentOrgId
                )
            );
            while ($member = $statement->fetch()) {
                $members[(int) $member['usr_id']] = array((string) $member['first_name'], (string) $member['last_name']);
            }
            $this->memberCache['named'] = $members;
        }

        return $this->memberCache['named'];
    }

    /**
     * Whether two names are the same names, spelt perhaps differently: they have the same number of
     * parts, and each part matches the one in the same place by namePartsMatch(). So "Juergen" and
     * "Jurgen" match "Jürgen", "Strasser" matches "Straßer" and "Novak" matches "Novák", but "Anna"
     * does not match "Anna Maria".
     *
     * @param string $given the name as the file gives it
     * @param string $stored the name in the member's profile
     */
    public static function namesMatch(string $given, string $stored): bool
    {
        $givenParts = self::nameParts($given);
        $storedParts = self::nameParts($stored);
        if ($givenParts === array() || count($givenParts) !== count($storedParts)) {
            return false;
        }
        foreach ($givenParts as $index => $part) {
            if (!self::namePartsMatch($part, $storedParts[$index])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the first names of a file name the member with the first names of a profile: every
     * first name the file gives matches one of the member's first names by namePartsMatch(). A
     * hyphen separates first names like a space, so "Anna", "Maria", "anna maria" and "Anna-Maria"
     * all match "Anna Maria", but "Anna Lena" does not.
     *
     * @param string $given the first names as the file gives them
     * @param string $stored the first names in the member's profile
     */
    public static function firstNamesMatch(string $given, string $stored): bool
    {
        $givenParts = self::nameParts($given);
        $storedParts = self::nameParts($stored);
        if ($givenParts === array()) {
            return false;
        }
        foreach ($givenParts as $part) {
            $found = false;
            foreach ($storedParts as $storedPart) {
                if (self::namePartsMatch($part, $storedPart)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        return true;
    }

    /**
     * The single names of a name field, in lower case.
     *
     * @param string $name the name field, possibly with several names
     * @return array<int,string> the names, split at spaces and hyphens
     */
    private static function nameParts(string $name): array
    {
        return preg_split('/[\s\-]+/u', mb_strtolower(trim($name)), -1, PREG_SPLIT_NO_EMPTY) ?: array();
    }

    /**
     * Whether two single names in lower case are the same name, written perhaps with or without
     * umlauts and accents. Each is compared in two plain spellings: with ä, ö and ü written as ae,
     * oe and ue, and with every accent left out; ß is ss in both. They match if either spelling is
     * the same. "jürgen" is therefore "juergen" and "jurgen", and "č" and "ć" are "c".
     *
     * @param string $given one name from the file, in lower case
     * @param string $stored one name from the profile, in lower case
     */
    private static function namePartsMatch(string $given, string $stored): bool
    {
        if ($given === $stored) {
            return true;
        }
        $umlauts = array('ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue');

        return self::withoutAccents(strtr($given, $umlauts)) === self::withoutAccents(strtr($stored, $umlauts))
            || self::withoutAccents($given) === self::withoutAccents($stored);
    }

    /**
     * A name in lower case with its accents left out: "novák" becomes "novak", "straße" "strasse".
     * The intl extension decomposes every accented letter, if it is installed; the letters of
     * PLAIN_LETTERS are covered without it as well.
     *
     * @param string $name the name, in lower case
     */
    private static function withoutAccents(string $name): string
    {
        $name = strtr($name, self::PLAIN_LETTERS);
        if (class_exists('Normalizer')) {
            $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $name = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }
        return $name;
    }

    /**
     * Check that an activity of the member may be recorded: the member belongs to this organization
     * now or belonged to it on the day the activity began, as ActivityService::save() requires.
     *
     * @param int $userId ID of the member the row is assigned to
     * @param string $label how the row named the member, for the message
     * @param string $beginDate begin date of the row's activity (Y-m-d)
     * @throws Exception|InvalidArgumentException if the member was no member on that day and is none now
     */
    private function assertMember(int $userId, string $label, string $beginDate): void
    {
        if (!$this->mayRecordActivityFor($userId, $beginDate)) {
            throw new InvalidArgumentException(
                'The member "' . $label . '" is not a member of this organization and was none on '
                . $beginDate . ', the day the activity began.'
            );
        }
    }

    /**
     * The provider a cell names, by short name or by name. An unknown provider is an error rather
     * than a silently created one: a typo would otherwise fill the provider list with near-copies.
     *
     * @throws Exception|InvalidArgumentException
     */
    private function resolveProvider(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        $this->providers ??= (new ProviderService($this->db))->findVisible();

        $matches = array();
        foreach (array('rqp_short_name', 'rqp_name') as $column) {
            foreach ($this->providers as $provider) {
                if (strcasecmp(trim((string) $provider[$column]), $value) === 0) {
                    $matches[(int) $provider['rqp_id']] = true;
                }
            }
            // A short name is the more specific handle: once it has matched, a provider whose
            // *name* happens to be the same string is not a second candidate.
            if ($matches !== array()) {
                break;
            }
        }

        if (count($matches) > 1) {
            throw new InvalidArgumentException('The provider "' . $value . '" is ambiguous.');
        }
        if ($matches === array()) {
            throw new InvalidArgumentException('The provider "' . $value . '" was not found.');
        }
        return (int) array_key_first($matches);
    }

    /**
     * The requirement type a `credit_X` / `period_X` suffix names for a member: its short name or its
     * id, among the organization's requirements and the member's own. Null when there is none.
     *
     * @return array<string,mixed>|null
     * @throws Exception|InvalidArgumentException
     */
    private function requirementByReference(string $reference, int $userId): ?array
    {
        $this->requirementTypes[$userId] ??= (new RequirementTypeService($this->db))->findTypes('', $userId);

        $matches = array();
        foreach ($this->requirementTypes[$userId] as $type) {
            $shortName = trim((string) $type['rqt_short_name']);
            if (($shortName !== '' && strcasecmp($shortName, $reference) === 0)
                || (ctype_digit($reference) && (int) $type['rqt_id'] === (int) $reference)) {
                $matches[] = $type;
            }
        }

        if (count($matches) > 1) {
            throw new InvalidArgumentException('The requirement "' . $reference . '" is ambiguous.');
        }
        if ($matches === array()) {
            return null;
        }
        if (!(bool) $matches[0]['rqt_active']) {
            throw new InvalidArgumentException(
                'The requirement "' . $matches[0]['rqt_name'] . '" is not active and takes no new credits.'
            );
        }
        return $matches[0];
    }

    /**
     * A credited period as the file wrote it, snapped to the period the requirement counts in.
     *
     * The period control of the activity form and this share `periodInputToDateForKind()`, so a file
     * may write "2026", "2026-03", "2026-W12" or a date, whichever the requirement's period is - and
     * a yearly requirement given a date still credits the year that date falls in.
     *
     * @param array<string,mixed> $type
     * @throws Exception|InvalidArgumentException
     */
    private function parsePeriod(string $raw, array $type, string $field): string
    {
        $entity = new RequirementType($this->db);
        $entity->setArray($type);
        $kind = FulfilmentService::periodControlKind($entity);

        // A quarter is written the way a file can write it - "2026-Q2" - and split into the two
        // values the control uses, because a spreadsheet has no pair of cells for one period.
        $quarter = '';
        if ($kind === 'quarter' && preg_match('/^(\d{4})-?Q([1-4])$/i', $raw, $match) === 1) {
            $raw = $match[1];
            $quarter = $match[2];
        }

        try {
            return FulfilmentService::normalizePeriodReference(
                $entity,
                FulfilmentService::periodInputToDateForKind($kind, $raw, $quarter)
            );
        } catch (Exception) {
            // A plain date is acceptable whatever the period unit is: it says which period.
            $date = $this->parseDate($raw, $field);
            if ($date === null) {
                throw new InvalidArgumentException(
                    'The value "' . $raw . '" in "' . $field . '" is not a period.'
                );
            }
            return FulfilmentService::normalizePeriodReference($entity, $date);
        }
    }

    /**
     * A date cell as Y-m-d, or null when it is empty.
     *
     * Three notations reach an import: ISO, the organization's own display format, and the number a
     * spreadsheet stores a date as. All three are accepted; nothing else is guessed, because a
     * silently misread date lands the activity in the wrong credited period and nothing downstream
     * can notice that it did.
     *
     * @throws InvalidArgumentException
     */
    private function parseDate(string $raw, string $field): ?string
    {
        global $gSettingsManager;

        if ($raw === '') {
            return null;
        }

        if (is_numeric($raw) && (float) $raw > 0 && (float) $raw <= self::MAX_EXCEL_SERIAL) {
            return date('Y-m-d', SpreadsheetDate::excelToTimestamp((float) $raw));
        }

        $formats = array('!Y-m-d');
        if (isset($gSettingsManager)) {
            $formats[] = '!' . $gSettingsManager->getString('system_date');
        }
        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $raw);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] + $errors['error_count']) === 0)) {
                return $date->format('Y-m-d');
            }
        }

        throw new InvalidArgumentException('The value "' . $raw . '" in "' . $field . '" is not a date.');
    }

    /**
     * A time cell as HH:MM:SS, or null when it is empty.
     *
     * A spreadsheet stores a time as the fraction of a day it is, which is why a bare "0.5" has to
     * mean noon here. A date with a time is the day number plus that fraction, and a calculation
     * such as a start time plus a duration can pass midnight. A cell formatted as a time shows only
     * the fraction in both cases, so that is what is read: "1.0416666666667" is 01:00.
     *
     * @param string $raw the cell value: a day fraction, a date-time serial, or a time written as H:MM or H:MM:SS
     * @param string $field the field the cell is mapped to, for the error message
     * @throws InvalidArgumentException
     */
    private function parseTime(string $raw, string $field): ?string
    {
        if ($raw === '') {
            return null;
        }

        if (is_numeric($raw) && (float) $raw >= 0 && (float) $raw <= self::MAX_EXCEL_SERIAL) {
            $seconds = (int) round(fmod((float) $raw, 1.0) * 86400) % 86400;
            return gmdate('H:i:s', $seconds);
        }
        if (preg_match('/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $raw) === 1) {
            $parts = array_map('intval', explode(':', $raw));
            return sprintf('%02d:%02d:%02d', $parts[0], $parts[1], $parts[2] ?? 0);
        }

        throw new InvalidArgumentException('The value "' . $raw . '" in "' . $field . '" is not a time.');
    }

    /**
     * A number cell, accepting the decimal comma a European spreadsheet writes.
     *
     * @throws InvalidArgumentException
     */
    private function parseNumber(string $raw, string $field): float
    {
        if (!str_contains($raw, '.') && substr_count($raw, ',') === 1) {
            $raw = str_replace(',', '.', $raw);
        }
        if (!is_numeric($raw)) {
            throw new InvalidArgumentException('The value "' . $raw . '" in "' . $field . '" is not a number.');
        }
        return (float) $raw;
    }

    /**
     * The canonical field name a header or an assignment key spells, or null if it is none.
     */
    public static function canonicalField(string $name): ?string
    {
        $name = strtolower(trim($name));

        if (in_array($name, self::ACTIVITY_FIELDS, true)
            || in_array($name, self::MEMBER_FIELDS, true)
            || $name === 'first_name') {
            return $name;
        }
        foreach (array('credit_', 'period_', self::PROFILE_FIELD_PREFIX) as $prefix) {
            if (str_starts_with($name, $prefix) && strlen($name) > strlen($prefix)) {
                return $name;
            }
        }
        return null;
    }

    /**
     * @param array<string,int> $mapping
     * @return array<string,int>
     * @throws InvalidArgumentException
     */
    private function validateMapping(array $mapping): array
    {
        foreach (array('title', 'begin_date') as $required) {
            if (!isset($mapping[$required])) {
                throw new InvalidArgumentException(
                    'The import mapping must include a "' . $required . '" column.'
                );
            }
        }

        $memberFields = array_values(array_filter(
            array_keys($mapping),
            static fn(string $field): bool => self::isMemberField($field)
        ));
        if (isset($mapping['last_name']) !== isset($mapping['first_name'])) {
            throw new InvalidArgumentException(
                'Identifying a member by name needs both a first_name and a last_name column.'
            );
        }
        foreach ($memberFields as $field) {
            if (str_starts_with($field, self::PROFILE_FIELD_PREFIX) && self::profileFieldId($field) === 0) {
                throw new InvalidArgumentException(
                    'The column "' . $field . '" names no profile field; use profile_ followed by the'
                    . ' internal name of one, for example profile_membership_number.'
                );
            }
        }

        // A period column without the credits it belongs to is a mapping the operator did not
        // finish, and ignoring it silently would drop the periods they meant to import.
        foreach (array_keys($mapping) as $field) {
            if (str_starts_with($field, 'period_')
                && !isset($mapping['credit_' . substr($field, strlen('period_'))])) {
                throw new InvalidArgumentException(
                    'The column "' . $field . '" has no matching "credit_'
                    . substr($field, strlen('period_')) . '" column.'
                );
            }
        }

        return $mapping;
    }

    /**
     * @param array<int,mixed> $row
     */
    private function isBlankRow(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<int,mixed> $row
     */
    private function cell(array $row, int $index): string
    {
        return array_key_exists($index, $row) ? trim((string) $row[$index]) : '';
    }

    /**
     * The fields only an administrator may map: which member a row belongs to, and what status an
     * activity arrives in. For everybody else the import assigns the rows to them and lets the
     * activity settings decide the status, exactly as the activity form does.
     *
     * The rule is a static one so that `resolveMapping()` stays free of the runtime: which columns
     * a file may carry is column policy, and §16 keeps that on the side of the seam that can be
     * tested without a database. Who is allowed to map them is the caller's answer, passed in.
     */
    public static function isRestrictedField(string $field): bool
    {
        return self::isMemberField($field)
            || $field === 'first_name'
            || $field === 'status';
    }

    /**
     * The first member identifier the mapping holds, or null when it holds none.
     *
     * @param array<string,int> $mapping the column index of each mapped field
     */
    private function mappedMemberField(array $mapping): ?string
    {
        return $this->mappedMemberFields($mapping)[0] ?? null;
    }

    /**
     * The member identifiers the mapping holds, the most specific first: the user's UUID, id and
     * login, then profile fields, then the name.
     *
     * @param array<string,int> $mapping the column index of each mapped field
     * @return array<int,string>
     */
    private function mappedMemberFields(array $mapping): array
    {
        $rank = static fn(string $field): int => match (true) {
            $field === 'user_uuid' => 0,
            $field === 'user_id' => 1,
            $field === 'user_login' => 2,
            $field === 'last_name' => 4,
            default => 3
        };

        $fields = array_values(array_filter(array_keys($mapping), static fn(string $field): bool => self::isMemberField($field)));
        usort($fields, static fn(string $a, string $b): int => $rank($a) <=> $rank($b));

        return $fields;
    }

    /**
     * Whether a field identifies the member of a row: one of MEMBER_FIELDS or a profile field.
     */
    public static function isMemberField(string $field): bool
    {
        return in_array($field, self::MEMBER_FIELDS, true)
            || (str_starts_with($field, self::PROFILE_FIELD_PREFIX) && strlen($field) > strlen(self::PROFILE_FIELD_PREFIX));
    }

    /**
     * The id of the profile field a `profile_X` field names, or 0 when there is none. X is the
     * field's internal name, in any letter case.
     */
    public static function profileFieldId(string $field): int
    {
        global $gProfileFields;

        $internal = strtoupper(substr($field, strlen(self::PROFILE_FIELD_PREFIX)));
        return $internal === '' ? 0 : (int) $gProfileFields->getProperty($internal, 'usf_id');
    }

    /**
     * @throws InvalidArgumentException
     */
    private function reader(string $filename, string $inputFormat): IReader
    {
        if (!is_file($filename) || !is_readable($filename)) {
            throw new InvalidArgumentException('The import file "' . $filename . '" is not readable.');
        }

        $size = (int) filesize($filename);
        if ($size === 0) {
            throw new InvalidArgumentException('The import file is empty.');
        }
        if ($size > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException(
                'The import file is ' . $size . ' bytes, more than the ' . self::MAX_FILE_BYTES
                . ' bytes this import accepts.'
            );
        }

        $inputFormat = strtoupper($inputFormat);
        if (!array_key_exists($inputFormat, self::INPUT_READERS)) {
            throw new InvalidArgumentException('Unsupported import format "' . $inputFormat . '".');
        }

        if ($inputFormat === 'AUTO') {
            return IOFactory::createReaderForFile($filename);
        }
        $readerClass = self::INPUT_READERS[$inputFormat];
        return new $readerClass();
    }

    /**
     * @param array<int,array<int,mixed>> $rows
     * @return array<int,array<int,mixed>>
     * @throws InvalidArgumentException
     */
    private function assertWithinLimits(array $rows): array
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException(
                'The worksheet has ' . count($rows) . ' rows, more than the ' . self::MAX_ROWS
                . ' this import accepts.'
            );
        }

        $columns = 0;
        foreach ($rows as $row) {
            $columns = max($columns, count($row));
        }
        if ($columns > self::MAX_COLUMNS) {
            throw new InvalidArgumentException(
                'The worksheet has ' . $columns . ' columns, more than the ' . self::MAX_COLUMNS
                . ' this import accepts.'
            );
        }
        if ($columns * count($rows) > self::MAX_CELLS) {
            throw new InvalidArgumentException(
                'The worksheet has more than the ' . self::MAX_CELLS . ' cells this import accepts.'
            );
        }

        return $rows;
    }
}
