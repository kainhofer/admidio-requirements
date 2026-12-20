<?php
namespace AdmidioPlugin\Requirements\Presenter;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Presenter\FormPresenter;
use AdmidioPlugin\Requirements\Service\ImportRowException;
use AdmidioPlugin\Requirements\Service\ImportService;
use AdmidioPlugin\Requirements\Service\RequirementTypeService;

/**
 * The import wizard of concept §12: choose a file, say which column is what, look at what would
 * happen, and only then confirm.
 *
 * The four pages are four presenter methods over one service. Nothing here parses a cell or decides
 * what a duplicate is - the wizard's whole job is to carry the operator's answers from one step to
 * the next and to render what `ImportService::analyse()` reported. The preview page in particular
 * renders a result; it does not produce one, which is what keeps "the preview writes nothing" a
 * property of the service rather than a promise of the page.
 *
 * State between the steps lives in the session, as the core contact import wizard does it: the
 * parsed rows are too large for a form field, and re-reading the upload on every step would parse
 * the file three times and require the operator to re-upload it after every correction.
 */
class ImportPresenter extends RequirementsPresenter
{
    /** Where the wizard keeps the parsed file and the answers given so far. */
    public const SESSION_KEY = 'requirements_import';

    /** How many rows each section of the preview renders before it is cut short. */
    private const PREVIEW_LIMIT = 500;

    /**
     * Step 1: the file, its format and how duplicates are to be treated.
     *
     * @throws Exception|\Smarty\Exception
     */
    public function createFileForm(): void
    {
        global $gL10n, $gCurrentSession;

        $this->setHtmlID('adm_requirements_import');
        $this->setHeadline($gL10n->get('PLG_REQUIREMENTS_IMPORT'));
        $this->addBackToActivities();

        $form = new FormPresenter(
            'adm_requirements_import_file_form',
            'requirements.import.file.tpl',
            $this->pageUrl('import.php', array('mode' => 'read')),
            $this,
            array('enableFileUpload' => true)
        );

        $formats = array(
            'AUTO' => $gL10n->get('SYS_AUTO_DETECT'),
            'XLSX' => $gL10n->get('SYS_EXCEL_2007_365'),
            'XLS' => $gL10n->get('SYS_EXCEL_97_2003'),
            'ODS' => $gL10n->get('SYS_ODF_SPREADSHEET'),
            'CSV' => $gL10n->get('SYS_COMMA_SEPARATED_FILE')
        );
        $form->addSelectBox('format', $gL10n->get('SYS_FORMAT'), $formats, array(
            'showContextDependentFirstEntry' => false,
            'defaultValue' => 'AUTO',
            'property' => FormPresenter::FIELD_REQUIRED
        ));
        $form->addFileUpload('userfile', $gL10n->get('SYS_CHOOSE_FILE'), array(
            'property' => FormPresenter::FIELD_REQUIRED,
            // The extensions as well: a browser checks a dropped file against this list, and a
            // dragged ZIP often arrives without a MIME type or with a generic one.
            'allowedMimeTypes' => array(
                '.csv',
                '.xlsx',
                '.xlsm',
                '.xls',
                '.ods',
                '.zip',
                'text/comma-separated-values',
                'text/csv',
                'text/plain',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/vnd.ms-excel.sheet.macroEnabled.12',
                'application/vnd.ms-excel',
                'application/vnd.oasis.opendocument.spreadsheet',
                'application/zip',
                'application/x-zip-compressed'
            ),
            'helpTextId' => 'PLG_REQUIREMENTS_IMPORT_ARCHIVE_HELP'
        ));
        $form->addInput('import_sheet', $gL10n->get('SYS_WORKSHEET_NAMEINDEX'), '', array(
            'helpTextId' => 'PLG_REQUIREMENTS_IMPORT_WORKSHEET_HELP'
        ));
        $form->addCheckbox('first_row_header', $gL10n->get('PLG_REQUIREMENTS_IMPORT_FIRST_ROW_HEADER'), true, array(
            'helpTextId' => 'PLG_REQUIREMENTS_IMPORT_FIRST_ROW_HEADER_HELP'
        ));

        $encodings = array('' => $gL10n->get('SYS_DEFAULT_ENCODING_UTF8'));
        foreach (ImportService::INPUT_ENCODINGS as $encoding) {
            $encodings[$encoding] = $encoding === 'GUESS' ? $gL10n->get('SYS_ENCODING_GUESS') : $encoding;
        }
        $form->addSelectBox('import_coding', $gL10n->get('SYS_CODING'), $encodings, array(
            'showContextDependentFirstEntry' => false
        ));
        $form->addSelectBox(
            'import_separator',
            $gL10n->get('SYS_SEPARATOR_FOR_CSV_FILE'),
            array_combine(
                array_keys(ImportService::CSV_DELIMITERS),
                array_keys(ImportService::CSV_DELIMITERS)
            ),
            array('showContextDependentFirstEntry' => true)
        );

        // Skipping is preselected: importing the same file a second time then changes nothing. The
        // service itself still has no default (REQ-DEC-008), so the command line must name one.
        $form->addSelectBox('duplicates', $gL10n->get('PLG_REQUIREMENTS_IMPORT_DUPLICATES'), array(
            'skip' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_DUPLICATES_SKIP'),
            'update' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_DUPLICATES_UPDATE'),
            'create' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_DUPLICATES_CREATE')
        ), array(
            'property' => FormPresenter::FIELD_REQUIRED,
            'defaultValue' => 'skip',
            'showContextDependentFirstEntry' => false,
            'helpTextId' => 'PLG_REQUIREMENTS_IMPORT_DUPLICATES_HELP'
        ));
        // Only an administrator's file names the members; a member's rows are their own.
        if ($this->isAdmin()) {
            $form->addCheckbox(
                'tolerant_names',
                $gL10n->get('PLG_REQUIREMENTS_IMPORT_TOLERANT_NAMES'),
                true,
                array('helpTextId' => 'PLG_REQUIREMENTS_IMPORT_TOLERANT_NAMES_HELP')
            );
        }

        $form->addSubmitButton('adm_button_next', $gL10n->get('SYS_NEXT'), array('icon' => 'bi-arrow-right'));

        // The worksheet is only asked for a spreadsheet, the encoding and the delimiter only for a CSV
        // file. With AUTO the format is not known before the file is read, so all of them stay. The
        // server ignores the fields that do not apply to the format, so hiding them is only a help.
        $this->addJavascript('
            function admReqImportFormatFields() {
                var format = $("#format").val();
                $("#import_sheet_group").toggle(format !== "CSV");
                $("#import_coding_group, #import_separator_group").toggle(format === "AUTO" || format === "CSV");
            }
            $("#format").on("change", admReqImportFormatFields);
            admReqImportFormatFields();
        ', true);

        $this->assignSmartyVariable('introduction', $gL10n->get('PLG_REQUIREMENTS_IMPORT_DESC'));
        $this->assignSmartyVariable('columnHelp', $this->columnHelp());
        $form->addToHtmlPage();
        $gCurrentSession->addFormObject($form);
    }

    /**
     * Step 2: which column is which field.
     *
     * Every field the file already named by its header comes pre-selected, so the common case is a
     * page the operator only has to confirm. The credit and period columns are offered per
     * requirement type rather than as free text: a short name mistyped here would be found only by
     * the preview, and only by somebody who noticed the missing credits.
     *
     * @throws Exception|\Smarty\Exception
     */
    public function createMappingForm(): void
    {
        global $gDb, $gL10n, $gCurrentSession;

        $state = self::state();
        $this->setHtmlID('adm_requirements_import_mapping');
        $this->setHeadline($gL10n->get('PLG_REQUIREMENTS_IMPORT_STEP', array($gL10n->get('SYS_ASSIGN_FIELDS'))));
        $this->addBackToActivities();

        // Only the suggestions, not a validated mapping: a file that is incomplete or maps one
        // field twice is what the operator is here to correct, and every column that was
        // recognised should still be pre-assigned for them.
        $suggested = ImportService::suggestMapping($state['rows'], $state['firstRowHeader'], $this->isAdmin());

        $columns = array('' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_COLUMN_UNUSED'));
        foreach ($this->columnLabels($state) as $index => $label) {
            $columns[(string) $index] = $label;
        }

        $form = new FormPresenter(
            'adm_requirements_import_mapping_form',
            'requirements.import.mapping.tpl',
            $this->pageUrl('import.php', array('mode' => 'map')),
            $this
        );

        $groups = array();
        if ($this->isAdmin()) {
            $memberFields = $this->addFields($form, $columns, $suggested, array(
                'user_login' => $gL10n->get('SYS_USERNAME'),
                'user_uuid' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_USER_UUID'),
                'first_name' => $gL10n->get('SYS_FIRSTNAME'),
                'last_name' => $gL10n->get('SYS_LASTNAME')
            ));
            array_push($memberFields, ...$this->addProfileFieldMapping($form, $columns, $suggested));
            $groups[] = array(
                'label' => $gL10n->get('SYS_MEMBER'),
                'help' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_MEMBER_DESC'),
                'fields' => $memberFields
            );
        }

        $activityFields = array(
            'title' => $gL10n->get('SYS_TITLE'),
            'begin_date' => $gL10n->get('PLG_REQUIREMENTS_BEGIN_DATE'),
            'begin_time' => $gL10n->get('PLG_REQUIREMENTS_BEGIN_TIME'),
            'end_date' => $gL10n->get('PLG_REQUIREMENTS_END_DATE'),
            'end_time' => $gL10n->get('PLG_REQUIREMENTS_END_TIME'),
            'certificate_date' => $gL10n->get('PLG_REQUIREMENTS_CERTIFICATE_DATE'),
            'provider' => $gL10n->get('PLG_REQUIREMENTS_PROVIDER'),
            'location' => $gL10n->get('PLG_REQUIREMENTS_LOCATION'),
            'attendance' => $gL10n->get('PLG_REQUIREMENTS_ATTENDANCE'),
            'description' => $gL10n->get('SYS_DESCRIPTION'),
            'url' => $gL10n->get('SYS_WEBSITE'),
            'comments' => $gL10n->get('SYS_COMMENT'),
            'source_key' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_SOURCE_KEY'),
            'duplicate' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_DUPLICATE_COLUMN'),
            'certificates' => $gL10n->get('PLG_REQUIREMENTS_FILES')
        );
        if ($this->isAdmin()) {
            $activityFields['status'] = $gL10n->get('PLG_REQUIREMENTS_STATUS');
        }
        $groups[] = array(
            'label' => $gL10n->get('PLG_REQUIREMENTS_ACTIVITY'),
            'help' => '',
            'fields' => $this->addFields($form, $columns, $suggested, $activityFields)
        );

        $creditFields = array();
        foreach ((new RequirementTypeService($gDb))->findTypes('', (int) $GLOBALS['gCurrentUser']->getValue('usr_id')) as $type) {
            if (!(bool) $type['rqt_active']) {
                continue;
            }
            // The fields are keyed by id, which the service accepts as well: a short name may hold
            // a space or a dot, which PHP turns into an underscore in a POST field name, and the
            // form would then refuse its own field. A header is still matched by short name.
            $id = (string) (int) $type['rqt_id'];
            $shortName = strtolower(trim((string) $type['rqt_short_name']));
            foreach (array('credit_', 'period_') as $prefix) {
                if ($shortName !== '' && isset($suggested[$prefix . $shortName])) {
                    $suggested[$prefix . $id] ??= $suggested[$prefix . $shortName];
                }
            }
            $creditFields['credit_' . $id] =
                $gL10n->get('PLG_REQUIREMENTS_CREDITS_CLAIMED') . ' - ' . $type['rqt_name'];
            $creditFields['period_' . $id] =
                $gL10n->get('PLG_REQUIREMENTS_CREDITED_PERIOD') . ' - ' . $type['rqt_name'];
        }
        if ($creditFields !== array()) {
            $groups[] = array(
                'label' => $gL10n->get('PLG_REQUIREMENTS_REQUIREMENT_TYPES'),
                'help' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_CREDITS_DESC'),
                'fields' => $this->addFields($form, $columns, $suggested, $creditFields)
            );
        }

        $form->addSubmitButton('adm_button_next', $gL10n->get('SYS_NEXT'), array('icon' => 'bi-arrow-right'));

        $this->assignSmartyVariable('groups', $groups);
        $this->assignSmartyVariable('sampleHeaders', array_values($this->columnLabels($state)));
        $this->assignSmartyVariable('sampleRows', $this->sampleRows($state));
        $this->assignSmartyVariable('sampleLabel', $gL10n->get('PLG_REQUIREMENTS_IMPORT_SAMPLE'));
        $form->addToHtmlPage();
        $gCurrentSession->addFormObject($form);
    }

    /**
     * Step 3: what an import would do, and the button that does it.
     *
     * @param array{summary:array<string,int>,rows:array<int,array<string,mixed>>} $result
     * @throws Exception|\Smarty\Exception
     */
    public function createPreview(array $result): void
    {
        global $gL10n, $gCurrentSession;

        $this->setHtmlID('adm_requirements_import_preview');
        $this->setHeadline($gL10n->get('PLG_REQUIREMENTS_IMPORT_STEP', array($gL10n->get('PLG_REQUIREMENTS_IMPORT_HEADLINE_PREVIEW'))));
        $this->addBackToActivities();

        $this->assignResult($result, false);

        // A row that failed on its member can be given one of the members the page suggests for
        // it, without starting over: the form only offers those, and validate() takes no other.
        $offers = ImportService::memberOffers($result);
        if ($offers !== array()) {
            $assign = new FormPresenter(
                'adm_requirements_import_assign_form',
                'requirements.import.problems.tpl',
                $this->pageUrl('import.php', array('mode' => 'assign')),
                $this,
                array('type' => 'vertical')
            );
            foreach ($offers as $rowNumber => $members) {
                $values = array();
                foreach ($members as $member) {
                    $values[(string) $member['id']] = $this->memberOption($member);
                }
                $assign->addSelectBox(
                    'assign_' . $rowNumber,
                    $gL10n->get('PLG_REQUIREMENTS_IMPORT_ASSIGN_ROW', array($rowNumber)),
                    $values,
                    array('firstEntry' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_ASSIGN_NONE'))
                );
            }
            $assign->addSubmitButton(
                'adm_button_assign',
                $gL10n->get('PLG_REQUIREMENTS_IMPORT_ASSIGN'),
                array('icon' => 'bi-person-check')
            );
            $this->assignSmartyVariable('assignable', true);
            $assign->addToHtmlPage();
            $gCurrentSession->addFormObject($assign);
        } else {
            $this->assignSmartyVariable('assignable', false);
            $this->addHtmlByTemplate('requirements.import.problems.tpl');
        }

        $form = new FormPresenter(
            'adm_requirements_import_preview_form',
            'requirements.import.preview.tpl',
            $this->pageUrl('import.php', array('mode' => 'import')),
            $this
        );
        if (self::canImport($result)) {
            $form->addSubmitButton(
                'adm_button_import',
                $gL10n->get('PLG_REQUIREMENTS_IMPORT_CONFIRM', array($result['summary']['create'])),
                array('icon' => 'bi-upload')
            );
        }
        $form->addToHtmlPage();
        $gCurrentSession->addFormObject($form);
    }

    /**
     * Whether the preview offers the button that starts the import, and asks the operator to check
     * the page before they click it.
     *
     * @param array{summary:array<string,int>,rows:array<int,array<string,mixed>>} $result the report
     *     of ImportService::analyse()
     */
    private static function canImport(array $result): bool
    {
        return $result['summary']['create'] > 0;
    }

    /**
     * How a member reads in the select box that assigns them to a row: the name with the values
     * of the identifying profile fields, so that two members of one name can be told apart.
     *
     * @param array<string,mixed> $member as ImportService describes it
     */
    private function memberOption(array $member): string
    {
        $identifiers = array();
        foreach ($member['identifiers'] ?? array() as $label => $value) {
            $identifiers[] = $label . ' ' . $value;
        }
        return $member['name'] . ($identifiers !== array() ? ' (' . implode(', ', $identifiers) . ')' : '');
    }

    /**
     * Step 4: what the import actually did.
     *
     * @param array{summary:array<string,int>,rows:array<int,array<string,mixed>>} $result
     * @throws Exception|\Smarty\Exception
     */
    public function createResult(array $result): void
    {
        global $gL10n;

        $this->setHtmlID('adm_requirements_import_result');
        $this->setHeadline($gL10n->get('PLG_REQUIREMENTS_IMPORT_STEP', array($gL10n->get('PLG_REQUIREMENTS_IMPORT_HEADLINE_RESULT'))));
        $this->addBackToActivities();

        $this->assignResult($result, true);
        $this->assignSmartyVariable('assignable', false);
        $this->addHtmlByTemplate('requirements.import.result.tpl');
    }

    /**
     * The rows of a preview or a result, in the shape the two templates read: the problems grouped
     * by what is wrong, and the other rows in sections of their own.
     *
     * Admidio's Smarty does not escape by default, and every value here came out of an uploaded
     * file, so each one is encoded on the way in, as the other plugin pages do it.
     *
     * @param array{summary:array<string,int>,rows:array<int,array<string,mixed>>} $result the report
     *     of ImportService::analyse() or ImportService::import()
     * @param bool $written whether the rows were imported, or only previewed
     * @throws Exception|\Smarty\Exception
     */
    private function assignResult(array $result, bool $written): void
    {
        global $gL10n;

        $sections = array('check' => array(), 'skip' => array(), 'ok' => array());
        foreach ($result['rows'] as $row) {
            $status = (string) $row['status'];
            if ($status === 'error') {
                continue;
            }
            if ($status === 'skip') {
                $sections['skip'][] = $this->displayRow($row);
            } elseif (!empty($row['memberChecked'])) {
                $sections['check'][] = $this->displayRow($row);
            } else {
                $sections['ok'][] = $this->displayRow($row);
            }
        }

        $titles = array(
            'check' => 'PLG_REQUIREMENTS_IMPORT_SECTION_CHECK',
            'skip' => 'PLG_REQUIREMENTS_IMPORT_SECTION_SKIPPED',
            'ok' => $written ? 'PLG_REQUIREMENTS_IMPORT_SECTION_IMPORTED' : 'PLG_REQUIREMENTS_IMPORT_SECTION_CREATE'
        );
        $tables = array();
        foreach ($sections as $key => $rows) {
            if ($rows === array()) {
                continue;
            }
            $tables[] = array(
                'id' => 'adm_requirements_import_' . $key,
                'title' => $gL10n->get($titles[$key], array(count($rows))),
                // Rows whose member was found by another spelling are worth a look before they are
                // imported; the others are there to be looked up, not read through.
                'open' => $key === 'check',
                'rows' => array_slice($rows, 0, self::PREVIEW_LIMIT),
                'truncated' => count($rows) > self::PREVIEW_LIMIT
                    ? $gL10n->get('PLG_REQUIREMENTS_IMPORT_TRUNCATED', array(self::PREVIEW_LIMIT, count($rows)))
                    : ''
            );
        }

        $summary = $gL10n->get(
            $written ? 'PLG_REQUIREMENTS_IMPORT_SUMMARY_DONE' : 'PLG_REQUIREMENTS_IMPORT_SUMMARY',
            array(
                $result['summary']['rows'],
                $result['summary']['create'],
                $result['summary']['skip'],
                $result['summary']['error']
            )
        );
        // Updates have a sentence of their own, so the summary of an import without any keeps its words.
        if (($result['summary']['update'] ?? 0) > 0) {
            $summary .= ' ' . $gL10n->get(
                $written ? 'PLG_REQUIREMENTS_IMPORT_SUMMARY_UPDATED' : 'PLG_REQUIREMENTS_IMPORT_SUMMARY_UPDATES',
                array($result['summary']['update'])
            );
        }

        $this->setContentFullWidth();
        $this->assignSmartyVariable('written', $written);
        // The preview tells the operator that nothing is saved yet, and the result whether anything was.
        $this->assignSmartyVariable('canImport', !$written && self::canImport($result));
        $this->assignSmartyVariable(
            'saved',
            $written && $result['summary']['create'] + ($result['summary']['update'] ?? 0) > 0
        );
        $this->assignSmartyVariable('problems', $this->displayProblems(self::groupProblems($result['rows'])));
        $this->assignSmartyVariable('problemCount', (int) $result['summary']['error']);
        $this->assignSmartyVariable('sections', $tables);
        $this->assignSmartyVariable('summary', $summary);
        $this->assignSmartyVariable('hasErrors', $result['summary']['error'] > 0);
        $this->assignSmartyVariable('hasRows', $result['rows'] !== array());
        $this->assignSmartyVariable('messageNoData', $gL10n->get('SYS_NO_ENTRIES'));
        $this->assignSmartyVariable('downloadUrl', $result['summary']['error'] > 0
            ? $this->pageUrl('import.php', array('mode' => 'problems')) : '');
        $this->assignSmartyVariable('activitiesUrl', $this->pageUrl('index.php'));
        $this->assignSmartyVariable('restartUrl', $this->pageUrl('import.php'));
    }

    /**
     * One row of a section table, encoded for the template.
     *
     * The credits are written short - "CPD: 5 (2026)" rather than the requirement's full name and
     * the first day of its period - and the certificates only by an icon, with their file names in
     * its tooltip, so that the row stays one line high.
     *
     * @param array<string,mixed> $row one row of the report
     * @return array<string,mixed> the values the table shows
     */
    private function displayRow(array $row): array
    {
        global $gL10n;

        $credits = array();
        foreach ($row['credits'] as $credit) {
            $credits[] = ($credit['label'] ?? $credit['requirement']) . ': ' . self::formatCredits($credit['claimed'])
                . ' (' . ($credit['periodLabel'] ?? $credit['period']) . ')';
        }
        $status = (string) $row['status'];

        return array(
            'row' => (int) $row['row'],
            'status' => $status,
            'statusText' => in_array($status, array('update', 'updated'), true)
                ? $gL10n->get(self::statusLabelKey($status)) : '',
            'member' => SecurityUtils::encodeHTML((string) $row['member']),
            'title' => SecurityUtils::encodeHTML((string) $row['title']),
            'begin' => SecurityUtils::encodeHTML((string) $row['begin']),
            'credits' => SecurityUtils::encodeHTML(implode(', ', $credits)),
            'certificates' => array_map(
                static fn(string $name): string => SecurityUtils::encodeHTML($name),
                $row['certificates'] ?? array()
            ),
            'certificateCount' => count($row['certificates'] ?? array()),
            'messages' => array_map(
                static fn(string $message): string => SecurityUtils::encodeHTML($message),
                $row['messages']
            ),
            'url' => isset($row['uuid'])
                ? $this->pageUrl('index.php', array('mode' => 'edit', 'uuid' => $row['uuid']))
                : ''
        );
    }

    /**
     * The rows that failed, grouped by what is wrong with them, so that a name that is missing from
     * the organization is listed once with all its rows rather than once per row:
     *
     * - notFound: one entry per name no member has, with members of a similar name;
     * - ambiguous: one entry per name or value several members have, with those members;
     * - conflicts: one entry per row whose member columns name different members;
     * - other: one entry per message, for every other error.
     *
     * Each row is given with the activity title and begin date the file has, which is how a row is
     * found again in the file when it is not by its number.
     *
     * @param array<int,array<string,mixed>> $rows the rows of the report
     * @return array{notFound:array<int,array<string,mixed>>,ambiguous:array<int,array<string,mixed>>,
     *     conflicts:array<int,array<string,mixed>>,other:array<int,array<string,mixed>>}
     */
    public static function groupProblems(array $rows): array
    {
        $groups = array('notFound' => array(), 'ambiguous' => array(), 'conflicts' => array(), 'other' => array());
        foreach ($rows as $row) {
            if (($row['status'] ?? '') !== 'error') {
                continue;
            }
            $where = array(
                'row' => (int) $row['row'],
                'title' => (string) $row['title'],
                'begin' => (string) $row['begin'],
                'others' => $row['problem']['others'] ?? array()
            );
            $problem = $row['problem'] ?? null;
            $kind = is_array($problem) ? (string) $problem['kind'] : '';

            if ($kind === ImportRowException::MEMBER_NOT_FOUND || $kind === ImportRowException::MEMBER_AMBIGUOUS) {
                $group = $kind === ImportRowException::MEMBER_NOT_FOUND ? 'notFound' : 'ambiguous';
                $name = (string) $problem['name'];
                $groups[$group][$name] ??= array(
                    'name' => $name,
                    'members' => $problem[$group === 'notFound' ? 'suggestions' : 'candidates'] ?? array(),
                    'rows' => array()
                );
                $groups[$group][$name]['rows'][] = $where;
            } elseif ($kind === ImportRowException::MEMBER_CONFLICT) {
                $groups['conflicts'][] = $where + array('columns' => $problem['columns']);
            } else {
                $message = implode(' ', $row['messages']);
                $groups['other'][$message] ??= array('message' => $message, 'rows' => array());
                $groups['other'][$message]['rows'][] = $where;
            }
        }

        foreach (array('notFound', 'ambiguous') as $group) {
            ksort($groups[$group], SORT_NATURAL | SORT_FLAG_CASE);
        }
        return array_map('array_values', $groups);
    }

    /**
     * The grouped problems, encoded for the template and with a profile link and the membership
     * period of each member they name.
     *
     * @param array<string,array<int,array<string,mixed>>> $groups the result of groupProblems()
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function displayProblems(array $groups): array
    {
        $encodeRows = fn(array $rows): array => array_map(
            fn(array $where): array => array(
                'row' => $where['row'],
                'title' => SecurityUtils::encodeHTML($where['title']),
                'begin' => SecurityUtils::encodeHTML($where['begin']),
                'others' => $this->displayColumns($where['others'] ?? array())
            ),
            $rows
        );

        $display = array();
        foreach (array('notFound', 'ambiguous') as $group) {
            $display[$group] = array();
            foreach ($groups[$group] as $entry) {
                $display[$group][] = array(
                    'name' => SecurityUtils::encodeHTML($entry['name']),
                    'members' => array_map(fn(array $member): array => $this->displayMember($member), $entry['members']),
                    'rows' => $encodeRows($entry['rows'])
                );
            }
        }
        $display['conflicts'] = array();
        foreach ($groups['conflicts'] as $entry) {
            $display['conflicts'][] = $encodeRows(array($entry))[0]
                + array('columns' => $this->displayColumns($entry['columns']));
        }
        $display['other'] = array();
        foreach ($groups['other'] as $entry) {
            $display['other'][] = array(
                'message' => SecurityUtils::encodeHTML($entry['message']),
                'rows' => $encodeRows($entry['rows'])
            );
        }
        return $display;
    }

    /**
     * The member columns of a row and whom each of them found, encoded for the template.
     *
     * @param array<int,array{column:string,value:string,member:?array<string,mixed>}> $columns as
     *     ImportService reports them
     * @return array<int,array{column:string,value:string,member:?array<string,string>}>
     */
    private function displayColumns(array $columns): array
    {
        return array_map(fn(array $column): array => array(
            'column' => SecurityUtils::encodeHTML((string) $column['column']),
            'value' => SecurityUtils::encodeHTML((string) $column['value']),
            'member' => is_array($column['member']) ? $this->displayMember($column['member']) : null
        ), $columns);
    }

    /**
     * A member named in a problem: the name, a link to the profile, and in brackets the values of
     * the identifying profile fields and the period of membership - which is what tells an old
     * account from the current one, and a namesake from the member meant.
     *
     * @param array<string,mixed> $member as ImportService describes it
     * @return array{name:string,url:string,membership:string}
     */
    private function displayMember(array $member): array
    {
        global $gL10n, $gSettingsManager;

        $format = static function (string $date) use ($gSettingsManager): string {
            $parsed = \DateTime::createFromFormat('Y-m-d', substr($date, 0, 10));
            return $parsed === false ? $date : $parsed->format($gSettingsManager->getString('system_date'));
        };
        $membership = '';
        if ($member['begin'] !== '') {
            $membership = str_starts_with($member['end'], '9999')
                ? $gL10n->get('PLG_REQUIREMENTS_IMPORT_MEMBER_SINCE', array($format($member['begin'])))
                : $gL10n->get('PLG_REQUIREMENTS_IMPORT_MEMBER_FROM_TO', array($format($member['begin']), $format($member['end'])));
        }

        $details = array();
        foreach ($member['identifiers'] ?? array() as $label => $value) {
            $details[] = $label . ' ' . $value;
        }
        if ($membership !== '') {
            $details[] = $membership;
        }

        return array(
            'name' => SecurityUtils::encodeHTML($member['name']),
            'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/profile/profile.php', array('user_uuid' => $member['uuid'])),
            'membership' => SecurityUtils::encodeHTML(implode(', ', $details))
        );
    }

    /**
     * Register one select box per field and return what the template needs to lay them out.
     *
     * @param array<string,string> $columns
     * @param array<string,int> $suggested
     * @param array<string,string> $fields
     * @return array<int,array{id:string,label:string}>
     * @throws Exception
     */
    private function addFields(
        FormPresenter $form,
        array $columns,
        array $suggested,
        array $fields
    ): array {
        $entries = array();
        foreach ($fields as $field => $label) {
            $form->addSelectBox('map_' . $field, $label, $columns, array(
                'showContextDependentFirstEntry' => false,
                'defaultValue' => isset($suggested[$field]) ? (string) $suggested[$field] : ''
            ));
            $entries[] = array('id' => 'map_' . $field, 'label' => $label);
        }

        return $entries;
    }

    /**
     * The member identified by a profile field - a member number, say: which field, and which
     * column holds it. The two answers become one `profile_<FIELD>` assignment in `import.php`, so
     * the service sees the same field a column headed `profile_membership_number` maps by itself.
     *
     * @param array<string,string> $columns
     * @param array<string,int> $suggested
     * @return array<int,array{id:string,label:string}>
     * @throws Exception
     */
    private function addProfileFieldMapping(FormPresenter $form, array $columns, array $suggested): array
    {
        global $gL10n, $gProfileFields;

        $fields = array('' => '');
        foreach ($gProfileFields->getProfileFields() as $internal => $field) {
            // The name is the pair of first and last name, mapped above; one half identifies nobody.
            if (in_array($internal, array('FIRST_NAME', 'LAST_NAME'), true)) {
                continue;
            }
            $fields[$internal] = (string) $field->getValue('usf_name');
        }

        $suggestedField = '';
        $suggestedColumn = '';
        foreach ($suggested as $field => $column) {
            if (str_starts_with($field, ImportService::PROFILE_FIELD_PREFIX)) {
                $suggestedField = strtoupper(substr($field, strlen(ImportService::PROFILE_FIELD_PREFIX)));
                $suggestedColumn = (string) $column;
            }
        }

        $form->addSelectBox('map_member_profile_field', $gL10n->get('PLG_REQUIREMENTS_IMPORT_PROFILE_FIELD'), $fields, array(
            'showContextDependentFirstEntry' => false,
            'defaultValue' => isset($fields[$suggestedField]) ? $suggestedField : '',
            'helpTextId' => 'PLG_REQUIREMENTS_IMPORT_PROFILE_FIELD_HELP'
        ));
        $form->addSelectBox('map_member_profile_column', $gL10n->get('PLG_REQUIREMENTS_IMPORT_PROFILE_FIELD_COLUMN'), $columns, array(
            'showContextDependentFirstEntry' => false,
            'defaultValue' => $suggestedColumn
        ));

        return array(
            array('id' => 'map_member_profile_field', 'label' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_PROFILE_FIELD')),
            array('id' => 'map_member_profile_column', 'label' => $gL10n->get('PLG_REQUIREMENTS_IMPORT_PROFILE_FIELD_COLUMN'))
        );
    }

    /**
     * The columns as the operator sees them: the header when there is one, otherwise the position.
     *
     * @param array<string,mixed> $state
     * @return array<int,string>
     * @throws Exception
     */
    private function columnLabels(array $state): array
    {
        global $gL10n;

        $labels = array();
        $headers = ImportService::headers($state['rows']);
        $count = max(array_map('count', $state['rows'])) ?: count($headers);

        for ($index = 0; $index < $count; ++$index) {
            $header = $state['firstRowHeader'] ? ($headers[$index] ?? '') : '';
            $labels[$index] = $header === ''
                ? $gL10n->get('PLG_REQUIREMENTS_IMPORT_COLUMN_NUMBER', array($index + 1))
                : SecurityUtils::encodeHTML($header);
        }

        return $labels;
    }

    /**
     * The first few data rows, so the operator can see what they are mapping.
     *
     * @param array<string,mixed> $state
     * @return array<int,array<int,string>>
     */
    private function sampleRows(array $state): array
    {
        $rows = array();
        foreach (array_slice($state['rows'], $state['firstRowHeader'] ? 1 : 0, 3) as $row) {
            $cells = array();
            foreach ($row as $value) {
                $cells[] = SecurityUtils::encodeHTML(mb_substr(trim((string) $value), 0, 60));
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /**
     * The header names a file may carry to be mapped without any clicking, as one readable line.
     *
     * A member sees only the names that would do anything for them: the member and status columns
     * are passed over for anybody who may not assign them, and listing them here would be an
     * invitation to add a column that is then silently ignored.
     *
     * @throws Exception
     */
    private function columnHelp(): string
    {
        $names = array();
        if ($this->isAdmin()) {
            $names = array('user_login', 'user_uuid', 'first_name', 'last_name', 'profile_<FIELD>');
        }
        foreach (ImportService::ACTIVITY_FIELDS as $field) {
            if ($this->isAdmin() || !ImportService::isRestrictedField($field)) {
                $names[] = $field;
            }
        }

        return implode(', ', array_merge($names, array('credit_<SHORTNAME>', 'period_<SHORTNAME>')));
    }

    /**
     * @throws Exception
     */
    private function addBackToActivities(): void
    {
        global $gL10n;

        $this->addPageFunctionsMenuItem(
            'menu_item_requirements_activities',
            $gL10n->get('PLG_REQUIREMENTS_ACTIVITIES'),
            $this->pageUrl('index.php'),
            'bi-clipboard-check'
        );
    }

    /**
     * The translation key a row status reads as, for the preview and the result table alike.
     */
    public static function statusLabelKey(string $status): string
    {
        return match ($status) {
            'create' => 'PLG_REQUIREMENTS_IMPORT_STATUS_CREATE',
            'imported' => 'PLG_REQUIREMENTS_IMPORT_STATUS_IMPORTED',
            'update' => 'PLG_REQUIREMENTS_IMPORT_STATUS_UPDATE',
            'updated' => 'PLG_REQUIREMENTS_IMPORT_STATUS_UPDATED',
            'skip' => 'PLG_REQUIREMENTS_IMPORT_STATUS_SKIPPED',
            default => 'PLG_REQUIREMENTS_IMPORT_STATUS_ERROR'
        };
    }

    /**
     * The wizard state, or a refusal if the operator arrived at a later step directly.
     *
     * @return array{rows:array<int,array<int,mixed>>,firstRowHeader:bool,duplicates:string,tolerantNames?:bool,
     *     memberOverrides?:array<int,int>}
     * @throws Exception
     */
    public static function state(): array
    {
        $state = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($state) || !isset($state['rows']) || $state['rows'] === array()) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        return $state;
    }
}
