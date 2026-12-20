<?php
namespace AdmidioPlugin\Requirements\Tests\Integration;

use AdmidioPlugin\Requirements\Database\RequirementsTables;
use AdmidioPlugin\Requirements\Entity\Activity;
use AdmidioPlugin\Requirements\Entity\Provider;
use AdmidioPlugin\Requirements\Entity\RequirementType;
use AdmidioPlugin\Requirements\RequirementsPlugin;
use AdmidioPlugin\Requirements\Service\ActivityService;
use AdmidioPlugin\Requirements\Service\ImportRowException;
use AdmidioPlugin\Requirements\Service\ImportService;
use AdmidioPlugin\Requirements\Service\ProviderService;
use AdmidioPlugin\Requirements\Service\RequirementTypeService;
use AdmidioPlugin\Requirements\Tests\Support\RequirementsDatabaseTestCase;
use InvalidArgumentException;
use PDO;
use PhpOffice\PhpSpreadsheet\Shared\Date as SpreadsheetDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

require_once dirname(__DIR__) . '/Support/RequirementsDatabaseTestCase.php';

/**
 * The CSV/XLSX import of concept §12, and the test list of §16.
 *
 * Two properties are worth more than the rest and are asserted directly rather than inferred:
 *
 * - **the preview writes nothing.** Not "writes nothing that survives" - nothing at all. The row
 *   counts of every plugin table are compared before and after, so a preview that wrote and rolled
 *   back would still pass, but one that opened a transaction at all is caught by the rollback test
 *   below, which runs outside the per-test transaction;
 * - **a row is one unit.** A row whose credits cannot be written leaves no activity behind either,
 *   and the rows before it stay.
 *
 * Everything else here is about refusing to guess: an ambiguous member, provider or requirement is
 * an error on that row and never a silent pick (REQ-DEC-008).
 */
final class ActivityImportTest extends RequirementsDatabaseTestCase
{
    /** @var array<int,string> files written by a test, removed afterwards */
    private array $temporaryFiles = array();

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->temporaryFiles = array();

        parent::tearDown();
    }

    public function testACsvFileBecomesActivitiesWithTheirCredits(): void
    {
        $member = $this->createMember('req_imp_csv');
        $type = $this->createRequirement('CPD', $member['rol_id'], 20.0);
        $short = (string) $type->getValue('rqt_short_name');

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'end_date', 'credit_' . $short),
            array('req_imp_csv', 'First aid', '2026-03-01', '2026-03-02', '8'),
            array('req_imp_csv', 'Rescue swimming', '2026-05-10', '', '4.5')
        ));

        $result = $this->import($file);

        $this->assertSame(2, $result['summary']['create']);
        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $this->assertSame(2, $result['summary']['credits']);

        $rows = $this->getDatabase()->getArrayFromSql(
            'SELECT rqa_title, rqa_begin_date, rqa_end_date, rac_credits_claimed, rac_period_reference
               FROM ' . RequirementsTables::activities() . '
         INNER JOIN ' . RequirementsTables::activityCredits() . ' ON rac_activity_id = rqa_id
              WHERE rqa_user_id = ?
           ORDER BY rqa_begin_date',
            array($member['usr_id'])
        );

        $this->assertCount(2, $rows);
        $this->assertSame('First aid', $rows[0]['rqa_title']);
        $this->assertSame('2026-03-02', $rows[0]['rqa_end_date']);
        $this->assertSame(8.0, (float) $rows[0]['rac_credits_claimed']);
        // No period column, so the contribution is credited to the period the activity falls in -
        // a yearly requirement, so the first day of 2026.
        $this->assertSame('2026-01-01', $rows[0]['rac_period_reference']);
        $this->assertSame(4.5, (float) $rows[1]['rac_credits_claimed']);

        // The report names the requirement by its short name and the period as its form shows it.
        $this->assertSame($short, $result['rows'][0]['credits'][0]['label']);
        $this->assertSame('2026', $result['rows'][0]['credits'][0]['periodLabel']);
    }

    /**
     * A row that repeats an existing activity updates it under the policy "update": the same
     * activity, with the columns the row fills in. An empty cell and a requirement the row does not
     * credit leave what the activity has.
     */
    public function testARepeatedRowUpdatesTheExistingActivity(): void
    {
        $member = $this->createMember('req_imp_update');
        $cpd = $this->createRequirement('CPD', $member['rol_id'], 20.0);
        $idd = $this->createRequirement('IDD', $member['rol_id'], 20.0);
        $cpdShort = (string) $cpd->getValue('rqt_short_name');
        $iddShort = (string) $idd->getValue('rqt_short_name');

        $first = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'end_date', 'location', 'credit_' . $cpdShort, 'credit_' . $iddShort),
            array('req_imp_update', 'Seminar', '2026-12-09', '2026-12-10', 'Vienna', '4', '4')
        )));
        $this->assertSame(1, $first['summary']['create'], $this->messages($first));

        $second = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'end_date', 'location', 'description', 'credit_' . $cpdShort, 'credit_' . $iddShort),
            array('req_imp_update', 'Seminar', '2026-12-09', '', 'Graz', 'Afternoon added', '6', '')
        )), array('duplicates' => 'update'));

        $this->assertSame(0, $second['summary']['error'], $this->messages($second));
        $this->assertSame(array('create' => 0, 'update' => 1), array_intersect_key($second['summary'], array('create' => 0, 'update' => 0)));
        $this->assertSame('updated', $second['rows'][0]['status']);
        $this->assertSame($first['rows'][0]['uuid'], $second['rows'][0]['uuid'], 'The existing activity is the one written.');

        $activity = $this->getDatabase()->queryPrepared(
            'SELECT rqa_id, rqa_end_date, rqa_location, rqa_description FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($member['usr_id'])
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $activity, 'No second activity.');
        $this->assertSame('2026-12-10', $activity[0]['rqa_end_date'], 'An empty cell leaves the end date.');
        $this->assertSame('Graz', $activity[0]['rqa_location']);
        $this->assertSame('Afternoon added', $activity[0]['rqa_description']);

        $credits = (new ActivityService($this->getDatabase()))->creditsForActivity((int) $activity[0]['rqa_id']);
        $this->assertSame(6.0, (float) $credits[(int) $cpd->getValue('rqt_id')]['rac_credits_claimed']);
        $this->assertSame(4.0, (float) $credits[(int) $idd->getValue('rqt_id')]['rac_credits_claimed'],
            'A requirement the row does not credit keeps its credit.');
    }

    /**
     * With several existing activities to choose from, the row cannot say which one it updates.
     */
    public function testARowMatchingSeveralActivitiesIsNotUpdated(): void
    {
        $this->createMember('req_imp_update_two');
        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date'),
            array('req_imp_update_two', 'Seminar', '2026-12-09')
        ));
        $this->import($file);
        $this->import($file);

        $result = $this->import($file, array('duplicates' => 'update'));

        $this->assertSame('error', $result['rows'][0]['status']);
        $this->assertStringContainsString('matches 2 existing activities', $result['rows'][0]['messages'][0]);
    }

    /**
     * A source key identifies the activity, so an update may correct the title and begin date that
     * would identify a row without a key. The key and the member stay as they are.
     */
    public function testAnUpdateBySourceKeyCorrectsTitleAndBeginDate(): void
    {
        $member = $this->createMember('req_imp_update_key');
        $first = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'source_key'),
            array('req_imp_update_key', 'Fisrt aid', '2026-03-01', 'EXT-0815')
        )));
        $this->assertSame(1, $first['summary']['create'], $this->messages($first));

        $result = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'source_key'),
            array('req_imp_update_key', 'First aid', '2026-03-02', 'EXT-0815')
        )), array('duplicates' => 'update'));

        $this->assertSame(1, $result['summary']['update'], $this->messages($result));
        $row = $this->getDatabase()->queryPrepared(
            'SELECT rqa_user_id, rqa_title, rqa_begin_date, rqa_source_key FROM ' . RequirementsTables::activities()
            . ' WHERE rqa_uuid = ?',
            array($first['rows'][0]['uuid'])
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('First aid', $row['rqa_title']);
        $this->assertSame('2026-03-02', $row['rqa_begin_date']);
        $this->assertSame('EXT-0815', $row['rqa_source_key']);
        $this->assertSame((int) $member['usr_id'], (int) $row['rqa_user_id']);
        $this->assertSame(1, $this->countActivities());
    }

    /**
     * A source key is recognised across members, but an update never moves an activity to another
     * member: a row naming a different member than the activity of its key is an error.
     */
    public function testAnUpdateBySourceKeyDoesNotChangeAnotherMembersActivity(): void
    {
        $owner = $this->createMember('req_imp_key_owner');
        $this->createMember('req_imp_key_other');
        $first = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'source_key'),
            array('req_imp_key_owner', 'First aid', '2026-03-01', 'EXT-0816')
        )));
        $this->assertSame(1, $first['summary']['create'], $this->messages($first));

        $result = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'location', 'source_key'),
            array('req_imp_key_other', 'First aid', '2026-03-01', 'Graz', 'EXT-0816')
        )), array('duplicates' => 'update'));

        $this->assertSame('error', $result['rows'][0]['status']);
        $this->assertStringContainsString('another member', $this->messages($result));
        $row = $this->getDatabase()->queryPrepared(
            'SELECT rqa_user_id, rqa_location FROM ' . RequirementsTables::activities() . ' WHERE rqa_uuid = ?',
            array($first['rows'][0]['uuid'])
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame((int) $owner['usr_id'], (int) $row['rqa_user_id']);
        $this->assertNull($row['rqa_location']);
    }

    /**
     * A member updates an activity only where the activity form would let them change it.
     */
    public function testAMemberCannotUpdateAnActivityTheyMayNotChange(): void
    {
        global $gCurrentOrgId;

        $this->enablePluginForCurrentOrganization(array(
            RequirementsPlugin::SETTING_ACTIVITY_OWNER_EDIT_POLICY => RequirementsPlugin::EDIT_POLICY_UNTIL_SUBMITTED
        ));
        $member = $this->createMember('req_imp_update_locked');
        (new ActivityService($this->getDatabase()))->save(new Activity($this->getDatabase()), array(
            'rqa_title' => 'Seminar', 'rqa_begin_date' => '2026-12-09', 'rqa_status' => 'submitted'
        ), $member['usr_id']);

        $file = $this->csv(array(
            array('title', 'begin_date', 'location'),
            array('Seminar', '2026-12-09', 'Graz')
        ));
        $user = $this->loadUserInOrganization($member['usr_id'], (int) $gCurrentOrgId);
        $result = $this->withCurrentUser($user, (int) $gCurrentOrgId, true, function () use ($file): array {
            return $this->import($file, array('duplicates' => 'update'));
        });

        $this->assertSame('error', $result['rows'][0]['status']);
        $this->assertStringContainsString('may not be changed', $result['rows'][0]['messages'][0]);
    }

    /**
     * The preview says which rows would update an activity, and changes nothing.
     */
    public function testThePreviewReportsAnUpdateWithoutWriting(): void
    {
        $member = $this->createMember('req_imp_update_preview');
        $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'location'),
            array('req_imp_update_preview', 'Seminar', '2026-12-09', 'Vienna')
        )));

        $service = new ImportService($this->getDatabase());
        $rows = $service->readFile($this->csv(array(
            array('user_login', 'title', 'begin_date', 'location'),
            array('req_imp_update_preview', 'Seminar', '2026-12-09', 'Graz')
        )));
        $result = $service->analyse($rows, $service->resolveMapping($rows), array('duplicates' => 'update'));

        $this->assertSame('update', $result['rows'][0]['status']);
        $this->assertSame(1, $result['summary']['update']);
        $this->assertSame('Vienna', $this->getDatabase()->queryPrepared(
            'SELECT rqa_location FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($member['usr_id'])
        )->fetchColumn());
    }

    /**
     * The duplicate column decides for its own row, "update" included.
     */
    public function testTheDuplicateColumnMayAskForAnUpdate(): void
    {
        $this->createMember('req_imp_update_column');
        $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date'),
            array('req_imp_update_column', 'Seminar', '2026-12-09'),
            array('req_imp_update_column', 'Workshop', '2026-12-10')
        )));

        $result = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'duplicate'),
            array('req_imp_update_column', 'Seminar', '2026-12-09', 'update'),
            array('req_imp_update_column', 'Workshop', '2026-12-10', '')
        )), array('duplicates' => 'skip'));

        $this->assertSame(array('updated', 'skip'), array_column($result['rows'], 'status'));
    }

    /**
     * Finding 165: the mapping form keys a requirement's fields by its id, because a short name with
     * a space or a dot cannot be a POST field name. The id has to reach the same requirement.
     */
    public function testCreditsAssignedByRequirementIdReachARequirementWithASpaceInItsShortName(): void
    {
        $member = $this->createMember('req_imp_by_id');
        $type = $this->createRequirement('First aid', $member['rol_id'], 20.0, array(), array(
            'rqt_short_name' => 'First aid'
        ));
        $id = (string) (int) $type->getValue('rqt_id');

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'Hours'),
            array('req_imp_by_id', 'Refresher', '2026-03-01', '8')
        ));

        $result = $this->import($file, array(), array('credit_' . $id => 'Hours'));

        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $this->assertSame(1, $result['summary']['credits']);
    }

    /**
     * §16 asks for actual XLSX parsing rather than a CSV renamed: the reader, the date serials and
     * the worksheet handling of a real workbook are what an operator meets, and none of them are
     * exercised by a comma-separated file.
     */
    public function testAnXlsxWorkbookIsParsedIncludingItsDateSerials(): void
    {
        $member = $this->createMember('req_imp_xlsx');
        $type = $this->createRequirement('CPD', $member['rol_id'], 20.0);
        $short = (string) $type->getValue('rqt_short_name');

        $file = $this->xlsx(array(
            'Courses' => array(
                array('user_login', 'title', 'begin_date', 'credit_' . $short),
                // A spreadsheet stores a date as the day serial it is, and a file exported from one
                // arrives carrying them rather than a formatted date.
                array('req_imp_xlsx', 'Refresher', SpreadsheetDate::stringToExcel('2026-02-01'), 6)
            )
        ));

        $result = $this->import($file, array(), array(), 'Courses');

        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $this->assertSame('2026-02-01', $result['rows'][0]['begin']);
        $this->assertSame('2026-02-01', $this->getDatabase()->queryPrepared(
            'SELECT rqa_begin_date FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($member['usr_id'])
        )->fetchColumn());
    }

    /**
     * Excel saves a workbook with macros as .xlsm, which is an XLSX file with a VBA part added. The
     * reader takes its sheets and leaves the macros alone. The upload of the web import arrives under
     * PHP's temporary name without an extension, so the file is also read from such a name.
     */
    public function testAnXlsmWorkbookWithMacrosIsImported(): void
    {
        $member = $this->createMember('req_imp_xlsm');
        $type = $this->createRequirement('CPD', $member['rol_id'], 20.0);
        $short = (string) $type->getValue('rqt_short_name');

        $file = $this->xlsx(array(
            'Attendance' => array(
                array('user_login', 'title', 'begin_date', 'credit_' . $short),
                array('req_imp_xlsm', 'Seminar', SpreadsheetDate::stringToExcel('2026-05-12'), 4)
            )
        ), 'xlsm');
        $this->assertStringContainsString(
            'macroEnabled',
            (string) file_get_contents('zip://' . $file . '#[Content_Types].xml'),
            'The test file must be a real macro-enabled workbook.'
        );

        $uploaded = $this->reserve('');
        $uploaded = substr($uploaded, 0, -1);
        $this->temporaryFiles[] = $uploaded;
        copy($file, $uploaded);

        $service = new ImportService($this->getDatabase());
        $this->assertSame(
            $service->readFile($file, 'AUTO', '', '', 'AUTO', 'Attendance'),
            $service->readFile($uploaded, 'AUTO', '', '', 'AUTO', 'Attendance')
        );

        $result = $this->import($uploaded, array(), array(), 'Attendance');

        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $this->assertSame('2026-05-12', $result['rows'][0]['begin']);
        $this->assertSame(1, $result['summary']['credits']);
    }

    public function testTheRequestedWorksheetIsTheOneThatIsImported(): void
    {
        $member = $this->createMember('req_imp_sheet');
        $this->createRequirement('CPD', $member['rol_id'], 20.0);

        $file = $this->xlsx(array(
            'Ignore me' => array(
                array('user_login', 'title', 'begin_date'),
                array('req_imp_sheet', 'Wrong sheet', '2026-01-01')
            ),
            'Import me' => array(
                array('user_login', 'title', 'begin_date'),
                array('req_imp_sheet', 'Right sheet', '2026-04-01')
            )
        ));

        $service = new ImportService($this->getDatabase());
        $this->assertSame(array('Ignore me', 'Import me'), $service->worksheets($file));

        $result = $this->import($file, array(), array(), 'Import me');

        $this->assertSame(1, $result['summary']['create']);
        $this->assertSame('Right sheet', $result['rows'][0]['title']);
    }

    /**
     * Without a named worksheet the import reads the first visible one, even when hidden sheets come
     * before it and one of them was the active sheet when the file was saved.
     */
    public function testWithoutANamedWorksheetTheFirstVisibleOneIsImported(): void
    {
        $member = $this->createMember('req_imp_visible');
        $this->createRequirement('CPD', $member['rol_id'], 20.0);

        $file = $this->xlsx(array(
            'Lookup' => array(
                array('user_login', 'title', 'begin_date'),
                array('req_imp_visible', 'Hidden sheet', '2026-01-01')
            ),
            'Attendance' => array(
                array('user_login', 'title', 'begin_date'),
                array('req_imp_visible', 'Visible sheet', '2026-04-01')
            ),
            'Old' => array(
                array('user_login', 'title', 'begin_date'),
                array('req_imp_visible', 'Second visible sheet', '2026-05-01')
            )
        ), 'xlsx', array('Lookup'));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['create']);
        $this->assertSame('Visible sheet', $result['rows'][0]['title']);
    }

    /**
     * A time arrives as the fraction of a day a spreadsheet stores, as a date-time serial, as the
     * result of a start time plus a duration that passes midnight, or as text. A cell formatted as a
     * time shows only the time of day in each case, and that is what is imported.
     */
    public function testATimeIsReadAsTheTimeOfDayASpreadsheetShows(): void
    {
        $member = $this->createMember('req_imp_time');

        $result = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'begin_time', 'end_time'),
            array('req_imp_time', 'Fraction', '2026-03-01', '0.375', '0.5'),
            array('req_imp_time', 'Past midnight', '2026-03-02', '0.9583333333333', '1.0416666666667'),
            array('req_imp_time', 'Midnight', '2026-03-03', '0.75', '1'),
            array('req_imp_time', 'Date and time', '2026-03-04', '46154.375', '46154.7083333333'),
            array('req_imp_time', 'Text', '2026-03-05', '9:00', '17:30:15')
        )));

        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $this->assertSame(
            array(
                array('09:00:00', '12:00:00'),
                array('23:00:00', '01:00:00'),
                array('18:00:00', '00:00:00'),
                array('09:00:00', '17:00:00'),
                array('09:00:00', '17:30:15')
            ),
            $this->getDatabase()->queryPrepared(
                'SELECT rqa_begin_time, rqa_end_time FROM ' . RequirementsTables::activities() . '
                  WHERE rqa_user_id = ? ORDER BY rqa_begin_date',
                array($member['usr_id'])
            )->fetchAll(PDO::FETCH_NUM)
        );
    }

    /**
     * A value that is neither a number a spreadsheet stores nor a time of day is refused.
     */
    public function testAValueThatIsNoTimeIsReported(): void
    {
        $this->createMember('req_imp_badtime');

        $result = $this->import($this->csv(array(
            array('user_login', 'title', 'begin_date', 'end_time'),
            array('req_imp_badtime', 'Late', '2026-03-01', '25:00'),
            array('req_imp_badtime', 'Negative', '2026-03-01', '-0.5')
        )));

        $this->assertSame(array('error', 'error'), array_column($result['rows'], 'status'));
        $this->assertStringContainsString('is not a time', $result['rows'][0]['messages'][0]);
    }

    /**
     * An attendance list often fills its import sheet with formulas that point to the sheet of
     * registrations. The import takes the result the spreadsheet program stored with each formula,
     * which also works with only the selected worksheet loaded.
     */
    public function testAFormulaIsImportedAsTheResultStoredWithIt(): void
    {
        $member = $this->createMember('req_imp_formula');
        $this->createRequirement('CPD', $member['rol_id'], 20.0);

        $file = $this->xlsx(array(
            'Registrations' => array(
                array('Seminar', 'Login'),
                array('Practice and law', 'req_imp_formula')
            ),
            'Import' => array(
                array('user_login', 'title', 'begin_date'),
                array('=Registrations!$B2', '=Registrations!$A2', '2026-04-01')
            )
        ));

        $result = $this->import($file, array(), array(), 'Import');

        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $this->assertSame('Practice and law', $result['rows'][0]['title']);
    }

    /**
     * The import never evaluates a formula: an untrusted document must not be handed a calculation
     * engine. A formula saved without its result is therefore refused rather than imported as its
     * text or calculated on the server.
     */
    public function testAFormulaWithoutAStoredResultIsRefused(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray(array(
            array('user_login', 'title', 'begin_date'),
            array('req_imp_formula', '=1+1', '2026-04-01')
        ));
        $file = $this->reserve('xlsx');
        $writer = new XlsxWriter($spreadsheet);
        $writer->setPreCalculateFormulas(false);
        $writer->save($file);
        $spreadsheet->disconnectWorksheets();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The cell B2 of the worksheet "Worksheet" contains a formula without a stored result.');

        (new ImportService($this->getDatabase()))->readFile($file);
    }

    /**
     * A CSV file has no formulas, so a cell that starts with "=" is text and stays so.
     */
    public function testACsvCellStartingWithAnEqualsSignStaysText(): void
    {
        $rows = (new ImportService($this->getDatabase()))->readFile($this->csv(array(
            array('title', 'begin_date'),
            array('=1+1', '2026-04-01')
        )));

        $this->assertSame('=1+1', $rows[1][0]);
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function unusableFiles(): array
    {
        return array(
            'a file that is not there' => array('missing', 'is not readable'),
            'an empty file' => array('empty', 'is empty'),
            // ImportService::MAX_ROWS, spelled out: a data provider is evaluated while the test
            // class is collected, before setUpBeforeClass() has registered the plugin autoloader.
            'more rows than the limit' => array('huge', 'more than the 5000')
        );
    }

    /**
     * @dataProvider unusableFiles
     */
    public function testAnUnusableFileIsRefusedBeforeAnythingIsRead(string $kind, string $message): void
    {
        $file = match ($kind) {
            'missing' => sys_get_temp_dir() . '/req_import_does_not_exist_' . uniqid() . '.csv',
            'empty' => $this->write('', 'csv'),
            default => $this->write(
                str_repeat("a,b\n", ImportService::MAX_ROWS + 10),
                'csv'
            )
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($message, '/') . '/');

        (new ImportService($this->getDatabase()))->readFile($file);
    }

    public function testAWorkbookWithTooManyWorksheetsIsRefused(): void
    {
        $sheets = array();
        for ($index = 0; $index <= ImportService::MAX_WORKSHEETS; ++$index) {
            $sheets['Sheet' . $index] = array(array('title'), array('x'));
        }
        $file = $this->xlsx($sheets);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/more than the ' . ImportService::MAX_WORKSHEETS . '/');

        (new ImportService($this->getDatabase()))->worksheets($file);
    }

    public function testAnAmbiguousMemberNameIsAnErrorOnThatRowAndNotAPick(): void
    {
        $orgId = (int) $GLOBALS['gCurrentOrgId'];
        $first = $this->createMember('req_imp_twin_a');
        $second = $this->fixture->createAndSaveUser('req_imp_twin_b', 'req_imp_twin_b@example.local', $orgId);
        $this->fixture->assignUserToRolePeriod((int) $second['usr_id'], $first['rol_id'], '1990-01-01', '9999-12-31');

        foreach (array($first['usr_id'], (int) $second['usr_id']) as $userId) {
            $this->nameMember($userId, 'Alex', 'Namesake');
        }

        $file = $this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Alex', 'Namesake', 'First aid', '2026-03-01')
        ));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['error']);
        $this->assertStringContainsString('Several members', $result['rows'][0]['messages'][0]);
        $this->assertSame(0, $this->countActivities());
    }

    /**
     * A member's old account - from an internship years ago, say - has the same name as their
     * current one. It was no membership on the day of the activity and is none now, so the
     * activity can only belong to the current account.
     */
    public function testOfTwoNamesakesTheOneWhoCouldAttendIsTaken(): void
    {
        $current = $this->createMember('req_imp_namesake_now');
        $old = $this->createFormerMember('req_imp_namesake_old', '2019-01-01', '2021-01-01');
        foreach (array($current['usr_id'], $old) as $userId) {
            $this->nameMember($userId, 'Dana', 'Twofold');
        }

        $result = $this->import($this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Dana', 'Twofold', 'Seminar 2026', '2026-03-01')
        )));

        $this->assertSame(1, $result['summary']['create'], $this->messages($result));
        $this->assertStringContainsString('only this one is a member', $this->messages($result));
        $this->assertSame(1, (int) $this->getDatabase()->queryPrepared(
            'SELECT COUNT(*) FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($current['usr_id'])
        )->fetchColumn());
    }

    /**
     * On a day both accounts were members - or the old one was, and the current one is a member
     * now - either could be meant, and the row stays an error.
     */
    public function testNamesakesWhoCouldBothHaveAttendedAreReported(): void
    {
        $current = $this->createMemberJoining('req_imp_both_now', '2022-01-01');
        $old = $this->createFormerMember('req_imp_both_old', '2019-01-01', '2021-01-01');
        foreach (array($current['usr_id'], $old) as $userId) {
            $this->nameMember($userId, 'Dana', 'Both');
        }

        $result = $this->import($this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Dana', 'Both', 'Seminar 2020', '2020-03-01')
        )));

        $this->assertSame(1, $result['summary']['error']);
        $this->assertStringContainsString('Several members', $this->messages($result));
        // The page shows when each account was a member, which is what tells them apart.
        $problem = $result['rows'][0]['problem'];
        $this->assertSame(ImportRowException::MEMBER_AMBIGUOUS, $problem['kind']);
        $periods = array_map(static fn(array $member): string => $member['begin'] . '/' . $member['end'], $problem['candidates']);
        sort($periods);
        $this->assertSame(array('2019-01-01/2021-01-01', '2022-01-01/9999-12-31'), $periods);
        $this->assertSame(0, $this->countActivities());
    }

    /**
     * A name nobody has is reported with the members who might have been meant - here one whose
     * last name differs by a letter and one with first and last name swapped - and with the title
     * and date of the row, which the import never got to.
     */
    public function testANameNobodyHasIsReportedWithSimilarMembers(): void
    {
        $close = $this->createMember('req_imp_similar_close');
        $this->nameMember($close['usr_id'], 'Julia', 'Brandstätter');
        $swapped = $this->createMember('req_imp_similar_swapped');
        $this->nameMember($swapped['usr_id'], 'Kurt', 'Example');

        $result = $this->import($this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Julia', 'Brandstetter', 'Seminar 2026', '2026-03-01'),
            array('Example', 'Kurt', 'Seminar 2026', '2026-03-01')
        )));

        $this->assertSame(array('error', 'error'), array_column($result['rows'], 'status'));
        $problem = $result['rows'][0]['problem'];
        $this->assertSame(ImportRowException::MEMBER_NOT_FOUND, $problem['kind']);
        $this->assertSame('Julia Brandstetter', $problem['name']);
        $this->assertSame(array('Julia Brandstätter'), array_column($problem['suggestions'], 'name'));
        $this->assertSame(array('Kurt Example'), array_column($result['rows'][1]['problem']['suggestions'], 'name'));
        $this->assertSame('Seminar 2026', $result['rows'][0]['title']);
        $this->assertSame('2026-03-01', $result['rows'][0]['begin']);
        $this->assertSame(array('Julia', 'Brandstetter', 'Seminar 2026', '2026-03-01'), $result['rows'][0]['cells']);
    }

    public function testAFormerMemberIsImportedForAnActivityDuringTheirMembership(): void
    {
        $former = $this->createFormerMember('req_imp_former', '2020-01-01', '2025-01-01');
        $this->nameMember($former, 'Erika', 'Former');

        $file = $this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Erika', 'Former', 'Seminar 2023', '2023-05-25')
        ));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['create'], $this->messages($result));
        $this->assertSame(0, $result['summary']['error']);
        $this->assertSame(1, (int) $this->getDatabase()->queryPrepared(
            'SELECT COUNT(*) FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($former)
        )->fetchColumn());
    }

    public function testAnActivityAfterTheMembershipEndedIsReportedInThePreview(): void
    {
        $this->createFormerMember('req_imp_left', '2020-01-01', '2025-01-01');

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date'),
            array('req_imp_left', 'Seminar 2026', '2026-03-01')
        ));
        $service = new ImportService($this->getDatabase());
        $rows = $service->readFile($file, 'AUTO', '', '', 'AUTO', '');

        $preview = $service->analyse($rows, $service->resolveMapping($rows, array()), array('duplicates' => 'create'));

        $this->assertSame(1, $preview['summary']['error']);
        $this->assertStringContainsString('was none on 2026-03-01', $this->messages($preview));
        $this->assertSame(0, $this->countActivities());
    }

    public function testAnAdministratorMaySaveAnActivityOfAFormerMemberOnlyFromTheirMembership(): void
    {
        $former = $this->createFormerMember('req_imp_save_former', '2020-01-01', '2025-01-01');
        $service = new ActivityService($this->getDatabase());

        $service->save(new Activity($this->getDatabase()), array(
            'rqa_title' => 'During the membership', 'rqa_begin_date' => '2024-06-01'
        ), $former);
        $this->assertSame(1, $this->countActivities());

        $this->assertRefusedWith('SYS_NO_RIGHTS', function () use ($service, $former): void {
            $service->save(new Activity($this->getDatabase()), array(
                'rqa_title' => 'After the membership', 'rqa_begin_date' => '2025-06-01'
            ), $former);
        });
        $this->assertSame(1, $this->countActivities());
    }

    public function testAMemberFoundByPartOfTheFirstNameIsMarkedOnTheRow(): void
    {
        $member = $this->createMember('req_imp_partial');
        $this->nameMember($member['usr_id'], 'Anna Maria', 'Partial');

        $file = $this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Anna', 'Partial', 'First aid', '2026-03-01')
        ));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['create'], $this->messages($result));
        $this->assertSame('Partial, Anna Maria', $result['rows'][0]['member']);
        $this->assertStringContainsString('part of the first name', $this->messages($result));
    }

    public function testAMemberFoundByAnotherSpellingIsMarkedOnTheRow(): void
    {
        $member = $this->createMember('req_imp_spelling');
        $this->nameMember($member['usr_id'], 'Jürgen', 'Straßer');

        $file = $this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Juergen', 'Strasser', 'First aid', '2026-03-01')
        ));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['create'], $this->messages($result));
        $this->assertSame('Straßer, Jürgen', $result['rows'][0]['member']);
        $this->assertStringContainsString('another spelling', $this->messages($result));
    }

    public function testAnotherSpellingIsTriedBeforePartOfTheFirstNames(): void
    {
        $spelling = $this->createMember('req_imp_spelling_first');
        $partial = $this->createMember('req_imp_partial_second');
        $this->nameMember($spelling['usr_id'], 'Jürgen', 'Order');
        $this->nameMember($partial['usr_id'], 'Jürgen Hans', 'Order');

        $file = $this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Juergen', 'Order', 'First aid', '2026-03-01')
        ));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['create'], $this->messages($result));
        $this->assertSame('Order, Jürgen', $result['rows'][0]['member']);
    }

    public function testAnExactNameWinsOverAPartialOne(): void
    {
        $exact = $this->createMember('req_imp_exact');
        $longer = $this->createMember('req_imp_longer');
        $this->nameMember($exact['usr_id'], 'Anna', 'Exact');
        $this->nameMember($longer['usr_id'], 'Anna Maria', 'Exact');

        $file = $this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Anna', 'Exact', 'First aid', '2026-03-01')
        ));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['create'], $this->messages($result));
        $this->assertSame('', $this->messages($result));
        $this->assertSame(1, (int) $this->getDatabase()->queryPrepared(
            'SELECT COUNT(*) FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($exact['usr_id'])
        )->fetchColumn());
    }

    public function testAPartialFirstNameOfSeveralMembersIsReportedAndNotGuessed(): void
    {
        $first = $this->createMember('req_imp_partial_a');
        $second = $this->createMember('req_imp_partial_b');
        $this->nameMember($first['usr_id'], 'Anna Maria', 'Twofold');
        $this->nameMember($second['usr_id'], 'Anna Lena', 'Twofold');

        $file = $this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Anna', 'Twofold', 'First aid', '2026-03-01')
        ));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['error']);
        $this->assertStringContainsString('matches several members', $this->messages($result));
        $this->assertSame(0, $this->countActivities());
    }

    public function testPartialFirstNamesCanBeSwitchedOff(): void
    {
        $member = $this->createMember('req_imp_exact_only');
        $this->nameMember($member['usr_id'], 'Anna Maria', 'Strict');

        $file = $this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Anna', 'Strict', 'First aid', '2026-03-01')
        ));

        $result = $this->import($file, array('tolerantNames' => false));

        $this->assertSame(1, $result['summary']['error']);
        $this->assertStringContainsString('No member of this organization is called', $this->messages($result));
    }

    public function testAnUnknownProviderIsAnErrorRatherThanANewProvider(): void
    {
        $member = $this->createMember('req_imp_prov');

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'provider'),
            array('req_imp_prov', 'First aid', '2026-03-01', 'Nobody Ltd')
        ));

        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['error']);
        $this->assertStringContainsString('"Nobody Ltd" was not found', $result['rows'][0]['messages'][0]);
        $this->assertSame(0, (int) $this->getDatabase()->queryPrepared(
            'SELECT COUNT(*) FROM ' . RequirementsTables::providers(),
            array()
        )->fetchColumn());
    }

    public function testAProviderIsMatchedByItsShortNameOrItsName(): void
    {
        $member = $this->createMember('req_imp_prov_ok');
        $provider = new Provider($this->getDatabase());
        (new ProviderService($this->getDatabase()))->save($provider, array(
            'rqp_name' => 'Red Cross Academy',
            'rqp_short_name' => 'RCA'
        ));

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'provider'),
            array('req_imp_prov_ok', 'By short name', '2026-03-01', 'RCA'),
            array('req_imp_prov_ok', 'By full name', '2026-03-02', 'Red Cross Academy')
        ));

        $result = $this->import($file);

        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $providerId = (int) $provider->getValue('rqp_id');
        $this->assertSame(array($providerId, $providerId), array_map('intval', $this->getDatabase()->queryPrepared(
            'SELECT rqa_provider_id FROM ' . RequirementsTables::activities()
            . ' WHERE rqa_user_id = ? ORDER BY rqa_begin_date',
            array($member['usr_id'])
        )->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * The activity is imported and the row says which credits were left out, so the preview shows
     * a misspelt requirement before anything is written.
     */
    public function testAnUnknownRequirementLeavesItsCreditsOutOfTheRow(): void
    {
        $this->createMember('req_imp_req');

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'credit_NOSUCH'),
            array('req_imp_req', 'First aid', '2026-03-01', '8')
        ));

        $result = $this->import($file);

        $this->assertSame(0, $result['summary']['error']);
        $this->assertSame(1, $result['summary']['create']);
        $this->assertStringContainsString('no requirement "nosuch"', $result['rows'][0]['messages'][0]);
        $this->assertSame(array(), $result['rows'][0]['credits']);
    }

    /**
     * A member's export carries a column for each of their own requirements. Imported for another
     * member, the credits go to that member's requirement of the same name, or are left out.
     */
    public function testOwnRequirementsAreThoseOfTheMemberOfTheRow(): void
    {
        $owner = $this->createMember('req_imp_own');
        $other = $this->createMember('req_imp_other');
        $this->asMember($owner['usr_id'], fn() => (new RequirementTypeService($this->getDatabase()))->saveOwnType(
            new RequirementType($this->getDatabase()),
            array(
                'rqt_name' => 'Own licence',
                'rqt_short_name' => 'OWN',
                'rqt_period_unit' => 'year',
                'rqt_period_anchor' => 'calendar',
                'rrr_required_credits' => 5.0,
                'rrr_valid_from' => '2020-01-01'
            )
        ));

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'credit_OWN'),
            array('req_imp_own', 'Licence course', '2026-03-01', '5'),
            array('req_imp_other', 'Licence course', '2026-03-01', '5')
        ));

        $result = $this->import($file);

        $this->assertSame(2, $result['summary']['create']);
        $this->assertSame('Own licence', $result['rows'][0]['credits'][0]['requirement']);
        $this->assertSame(array(), $result['rows'][1]['credits']);
        $this->assertStringContainsString('no requirement "own"', $result['rows'][1]['messages'][0]);
    }

    /**
     * @return array<string,array{0:string,1:int,2:int}>
     */
    public static function duplicatePolicies(): array
    {
        return array(
            'skip keeps the one that is there' => array('skip', 0, 1),
            'create adds the second copy' => array('create', 1, 2)
        );
    }

    /**
     * @dataProvider duplicatePolicies
     */
    public function testTheDuplicatePolicyDecidesWhatARepeatedRowDoes(
        string $policy,
        int $expectedCreated,
        int $expectedActivities
    ): void {
        $member = $this->createMember('req_imp_dup');
        $type = $this->createRequirement('CPD', $member['rol_id'], 20.0);
        $this->createCreditedActivity($member['usr_id'], $type, '2026-03-01', 8.0);
        $existing = (string) $this->getDatabase()->queryPrepared(
            'SELECT rqa_title FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($member['usr_id'])
        )->fetchColumn();

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date'),
            array('req_imp_dup', $existing, '2026-03-01')
        ));

        $result = $this->import($file, array('duplicates' => $policy));

        $this->assertSame($expectedCreated, $result['summary']['create'], $this->messages($result));
        $this->assertSame($policy === 'skip' ? 1 : 0, $result['summary']['skip']);
        $this->assertSame($expectedActivities, $this->countActivities());
        $this->assertNotSame(array(), $result['rows'][0]['duplicates'], 'the candidate is reported either way');
    }

    /**
     * REQ-DEC-008 leaves the policy without a default. An import that guessed would be the one
     * mistake nobody notices: the rows land, and the correction becomes a second attendance.
     */
    public function testAnImportWithoutAnExplicitDuplicatePolicyIsRefused(): void
    {
        $this->createMember('req_imp_nopolicy');
        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date'),
            array('req_imp_nopolicy', 'First aid', '2026-03-01')
        ));

        $service = new ImportService($this->getDatabase());
        $rows = $service->readFile($file);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicate policy must be given explicitly');

        $service->analyse($rows, $service->resolveMapping($rows), array());
    }

    /**
     * A source key says which record a row is, so a re-import of the same export is recognised even
     * when the title has been corrected in the meantime - which is what an exact-field match cannot
     * do and why §12 prefers a key when the source provides one.
     */
    public function testASourceKeyIdentifiesTheRowEvenWhenTheTitleChanged(): void
    {
        $member = $this->createMember('req_imp_key');

        $first = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'source_key'),
            array('req_imp_key', 'Fisrt aid', '2026-03-01', 'EXT-4711')
        ));
        $this->assertSame(1, $this->import($first)['summary']['create']);

        $second = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'source_key'),
            array('req_imp_key', 'First aid', '2026-03-01', 'EXT-4711')
        ));
        $result = $this->import($second, array('duplicates' => 'skip'));

        $this->assertSame(1, $result['summary']['skip']);
        $this->assertStringContainsString('EXT-4711', $result['rows'][0]['messages'][0]);
        $this->assertSame(1, $this->countActivities());
    }

    public function testARowMayOverruleTheImportLevelDuplicatePolicy(): void
    {
        $member = $this->createMember('req_imp_rowpolicy');
        $type = $this->createRequirement('CPD', $member['rol_id'], 20.0);
        $this->createCreditedActivity($member['usr_id'], $type, '2026-03-01', 8.0);
        $existing = (string) $this->getDatabase()->queryPrepared(
            'SELECT rqa_title FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($member['usr_id'])
        )->fetchColumn();

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'duplicate'),
            array('req_imp_rowpolicy', $existing, '2026-03-01', 'create')
        ));

        $result = $this->import($file, array('duplicates' => 'skip'));

        $this->assertSame(1, $result['summary']['create'], $this->messages($result));
        $this->assertSame(2, $this->countActivities());
    }

    /**
     * The preview writes nothing. Not "nothing that survives": `analyse()` opens no transaction and
     * builds no entity, so there is nothing to roll back - which is why the guarantee still holds
     * when a caller has a transaction of its own open around it.
     */
    public function testThePreviewWritesNothing(): void
    {
        $member = $this->createMember('req_imp_preview');
        $type = $this->createRequirement('CPD', $member['rol_id'], 20.0);
        $short = (string) $type->getValue('rqt_short_name');

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'credit_' . $short),
            array('req_imp_preview', 'First aid', '2026-03-01', '8'),
            array('req_imp_preview', 'Broken', 'not a date', '3')
        ));

        $before = $this->tableCounts();
        $service = new ImportService($this->getDatabase());
        $rows = $service->readFile($file);
        $result = $service->analyse($rows, $service->resolveMapping($rows), array('duplicates' => 'create'));

        $this->assertSame($before, $this->tableCounts(), 'a preview may not write a single row');
        $this->assertSame(1, $result['summary']['create']);
        $this->assertSame(1, $result['summary']['error']);
        $this->assertSame('create', $result['rows'][0]['status']);
        $this->assertStringContainsString('is not a date', $result['rows'][1]['messages'][0]);
        // The preview reports the credits it would write, which is what a reviewer confirms.
        $this->assertSame(8.0, $result['rows'][0]['credits'][0]['claimed']);
    }

    /**
     * A row is one unit and the rows around it are not.
     *
     * This runs outside the per-test transaction: the import rolls a row back on purpose, and
     * `Database::rollback()` unwinds every open transaction rather than the innermost one, so the
     * fixtures would go with it and the failure would read as "nothing was imported".
     */
    public function testAFailingRowRollsBackAloneAndLeavesTheOthersStanding(): void
    {
        $this->outsideTheTestTransaction(function (): void {
            $member = $this->createMember('req_imp_rollback');
            $type = $this->createRequirement('CPD', $member['rol_id'], 20.0);
            $short = (string) $type->getValue('rqt_short_name');

            // The middle row's activity is fine and its credit is not: the period is nonsense, so
            // the write fails after the activity has been saved inside the row's transaction.
            $file = $this->csv(array(
                array('user_login', 'title', 'begin_date', 'credit_' . $short, 'period_' . $short),
                array('req_imp_rollback', 'Good one', '2026-03-01', '8', '2026'),
                array('req_imp_rollback', 'Half written', '2026-04-01', '5', 'not a period'),
                array('req_imp_rollback', 'Good two', '2026-05-01', '3', '2026')
            ));

            $result = $this->import($file);

            $this->assertSame(2, $result['summary']['create'], $this->messages($result));
            $this->assertSame(1, $result['summary']['error']);

            $titles = $this->getDatabase()->queryPrepared(
                'SELECT rqa_title FROM ' . RequirementsTables::activities()
                . ' WHERE rqa_user_id = ? ORDER BY rqa_begin_date',
                array($member['usr_id'])
            )->fetchAll(\PDO::FETCH_COLUMN);

            $this->assertSame(
                array('Good one', 'Good two'),
                $titles,
                'the failed row leaves no activity behind, and the rows around it stay'
            );
        });
    }

    /**
     * §12 assigns a normal user's rows server-side. A member's file that names somebody else is not
     * refused - a course provider's export plausibly carries a name column - but the name in it is
     * not what decides who the activity belongs to.
     */
    public function testAMemberColumnInANormalMembersFileIsIgnoredRatherThanObeyed(): void
    {
        $member = $this->createMember('req_imp_member');
        $other = $this->createMember('req_imp_other');
        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date'),
            array('req_imp_other', 'First aid', '2026-03-01')
        ));

        $this->asMember($member['usr_id'], function () use ($file): void {
            $service = new ImportService($this->getDatabase());
            $rows = $service->readFile($file);

            $mapping = $service->resolveMapping($rows, array(), true, false);
            $this->assertArrayNotHasKey('user_login', $mapping);

            $service->import($rows, $mapping, array('duplicates' => 'create'));
        });

        $this->assertSame($member['usr_id'], (int) $this->getDatabase()->queryPrepared(
            'SELECT rqa_user_id FROM ' . RequirementsTables::activities(),
            array()
        )->fetchColumn(), 'the row belongs to the member who imported it, not to the one it names');
        $this->assertNotSame($other['usr_id'], $member['usr_id']);
    }

    /**
     * The backstop behind that: a mapping built by hand - which the wizard cannot produce, but a
     * caller of the service can - is refused rather than quietly reassigned.
     */
    public function testANormalMemberIsRefusedAMemberColumnThatWasMappedByHand(): void
    {
        $member = $this->createMember('req_imp_handmapped');
        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date'),
            array('somebody_else', 'First aid', '2026-03-01')
        ));

        $this->asMember($member['usr_id'], function () use ($file): void {
            $service = new ImportService($this->getDatabase());
            $rows = $service->readFile($file);

            $this->assertRefusedWith('SYS_NO_RIGHTS', function () use ($service, $rows): void {
                $service->analyse(
                    $rows,
                    array('user_login' => 0, 'title' => 1, 'begin_date' => 2),
                    array('duplicates' => 'create')
                );
            });
        });

        $this->assertSame(0, $this->countActivities());
    }

    public function testAMembersOwnImportIsAssignedToThem(): void
    {
        $member = $this->createMember('req_imp_own');
        $file = $this->csv(array(
            array('title', 'begin_date'),
            array('First aid', '2026-03-01')
        ));

        $this->asMember($member['usr_id'], function () use ($file): void {
            $service = new ImportService($this->getDatabase());
            $rows = $service->readFile($file);
            $service->import($rows, $service->resolveMapping($rows), array('duplicates' => 'create'));
        });

        $this->assertSame($member['usr_id'], (int) $this->getDatabase()->queryPrepared(
            'SELECT rqa_user_id FROM ' . RequirementsTables::activities(),
            array()
        )->fetchColumn());
    }

    /**
     * A credited period may be written the way the requirement counts, and a plain date still says
     * which period it means - the same two answers the activity form's period control accepts.
     */
    public function testACreditedPeriodMayBeWrittenAsAPeriodOrAsADate(): void
    {
        $member = $this->createMember('req_imp_period');
        $type = $this->createRequirement('CPD', $member['rol_id'], 20.0, array(), array(
            'rqt_period_unit' => 'quarter'
        ));
        $short = (string) $type->getValue('rqt_short_name');

        $file = $this->csv(array(
            array('user_login', 'title', 'begin_date', 'credit_' . $short, 'period_' . $short),
            array('req_imp_period', 'As a quarter', '2026-01-15', '4', '2026-Q2'),
            array('req_imp_period', 'As a date', '2026-01-16', '4', '2026-08-20')
        ));

        $result = $this->import($file);

        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $this->assertSame(
            array('2026-04-01', '2026-07-01'),
            $this->getDatabase()->queryPrepared(
                'SELECT rac_period_reference FROM ' . RequirementsTables::activityCredits()
                . ' INNER JOIN ' . RequirementsTables::activities() . ' ON rqa_id = rac_activity_id'
                . ' ORDER BY rqa_begin_date',
                array()
            )->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * Run an import as the administrator the test case logs in as.
     *
     * @param array<string,mixed> $options
     * @param array<string,string> $assignments
     * @return array{summary:array<string,int>,rows:array<int,array<string,mixed>>}
     */
    /**
     * A member number - or any other profile field - identifies the member of a row.
     */
    public function testAProfileFieldIdentifiesTheMember(): void
    {
        $member = $this->createMember('req_imp_profile');
        $this->setProfileValue($member['usr_id'], 'EMAIL', 'member.number@example.local');

        $file = $this->csv(array(
            array('profile_email', 'title', 'begin_date'),
            array('member.number@example.local', 'First aid', '2026-03-01')
        ));
        $result = $this->import($file);

        $this->assertSame(1, $result['summary']['create'], json_encode($result['rows']));
        $owner = $this->getDatabase()->queryPrepared(
            'SELECT rqa_user_id FROM ' . RequirementsTables::activities() . ' WHERE rqa_uuid = ?',
            array($result['rows'][0]['uuid'])
        )->fetchColumn();
        $this->assertSame($member['usr_id'], (int) $owner);
    }

    public function testAProfileFieldValueSharedByTwoMembersIsReportedAndNotGuessed(): void
    {
        foreach (array('req_imp_profile_a', 'req_imp_profile_b') as $login) {
            $member = $this->createMember($login);
            $this->setProfileValue($member['usr_id'], 'EMAIL', 'shared@example.local');
        }

        $result = $this->import($this->csv(array(
            array('profile_email', 'title', 'begin_date'),
            array('shared@example.local', 'First aid', '2026-03-01'),
            array('nobody@example.local', 'First aid', '2026-03-01')
        )));

        $this->assertSame(array('error', 'error'), array_column($result['rows'], 'status'));
        $this->assertStringContainsString('Several members', $result['rows'][0]['messages'][0]);
        $this->assertStringContainsString('No member', $result['rows'][1]['messages'][0]);
    }

    /**
     * An attendance list has a member number for some people and only the name for others. With
     * both mapped, each row uses what it has.
     */
    public function testEachRowUsesTheMemberIdentifiersItHasAValueFor(): void
    {
        $numbered = $this->createMember('req_imp_multi_a');
        $this->setProfileValue($numbered['usr_id'], 'EMAIL', 'numbered@example.local');
        $this->nameMember($numbered['usr_id'], 'Nora', 'Numbered');
        $named = $this->createMember('req_imp_multi_b');
        $this->nameMember($named['usr_id'], 'Nina', 'Named');

        $result = $this->import($this->csv(array(
            array('first_name', 'last_name', 'profile_email', 'title', 'begin_date'),
            array('', '', 'numbered@example.local', 'First aid', '2026-03-01'),
            array('Nina', 'Named', '', 'First aid', '2026-03-01'),
            array('Nora', 'Numbered', 'numbered@example.local', 'Refresher', '2026-03-02')
        )));

        $this->assertSame(0, $result['summary']['error'], $this->messages($result));
        $owners = $this->getDatabase()->queryPrepared(
            'SELECT rqa_user_id FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id IN (?, ?)
              ORDER BY rqa_begin_date, rqa_user_id',
            array($numbered['usr_id'], $named['usr_id'])
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(
            array_map('strval', array($numbered['usr_id'], $named['usr_id'], $numbered['usr_id'])),
            array_map('strval', $owners)
        );
        $this->assertSame('Numbered, Nora', $result['rows'][2]['member']);
    }

    /**
     * Two filled identifiers that name different members are a contradiction the import does not
     * resolve by preferring one of them. A row without any identifier names nobody.
     */
    public function testIdentifiersThatNameDifferentMembersOrNobodyAreReported(): void
    {
        $first = $this->createMember('req_imp_conflict_a');
        $this->setProfileValue($first['usr_id'], 'EMAIL', 'conflict@example.local');
        $second = $this->createMember('req_imp_conflict_b');
        $this->nameMember($second['usr_id'], 'Clara', 'Conflict');

        $result = $this->import($this->csv(array(
            array('first_name', 'last_name', 'profile_email', 'title', 'begin_date'),
            array('Clara', 'Conflict', 'conflict@example.local', 'First aid', '2026-03-01'),
            array('', '', '', 'First aid', '2026-03-01')
        )));

        $this->assertSame(array('error', 'error'), array_column($result['rows'], 'status'));
        $this->assertStringContainsString('name different members', $result['rows'][0]['messages'][0]);
        $this->assertStringContainsString('names no member', $result['rows'][1]['messages'][0]);
    }

    /**
     * A member who registered under an earlier name is not found by it, but their member number
     * finds them - and a member number with a typo finds nobody, while the name finds the member.
     * The row reports what the other column found, with the member's value of the identifying
     * field, and offers that member for assigning by hand.
     */
    public function testWhatTheOtherColumnFoundIsReportedAndOffered(): void
    {
        $renamed = $this->createMember('req_imp_renamed');
        $this->nameMember($renamed['usr_id'], 'Fiona', 'Married');
        $this->setProfileValue($renamed['usr_id'], 'EMAIL', 'renamed@example.local');
        $typo = $this->createMember('req_imp_typo');
        $this->nameMember($typo['usr_id'], 'Theo', 'Typo');
        $this->setProfileValue($typo['usr_id'], 'EMAIL', 'theo@example.local');

        $service = new ImportService($this->getDatabase());
        $rows = $service->readFile($this->csv(array(
            array('first_name', 'last_name', 'profile_email', 'title', 'begin_date'),
            array('Fiona', 'Maiden', 'renamed@example.local', 'First aid', '2026-03-01'),
            array('Theo', 'Typo', 'theo@exmaple.local', 'First aid', '2026-03-01')
        )), 'AUTO', '', '', 'AUTO', '');
        $mapping = $service->resolveMapping($rows, array());
        $preview = $service->analyse($rows, $mapping, array('duplicates' => 'create'));

        $this->assertSame(array('error', 'error'), array_column($preview['rows'], 'status'));
        $others = $preview['rows'][0]['problem']['others'];
        $this->assertSame('profile_email', $others[0]['column']);
        $this->assertSame('Fiona Married', $others[0]['member']['name']);
        $this->assertContains('renamed@example.local', $others[0]['member']['identifiers']);
        $this->assertStringContainsString('names Fiona Married', $preview['rows'][0]['messages'][0]);
        $this->assertSame('Theo Typo', $preview['rows'][1]['problem']['others'][0]['member']['name']);

        $offers = ImportService::memberOffers($preview);
        $this->assertSame(array($renamed['usr_id']), array_column($offers[2], 'id'));
        $this->assertSame(array($typo['usr_id']), array_column($offers[3], 'id'));

        // Assigned by hand, both rows are imported for the members chosen.
        $result = $service->import($rows, $mapping, array(
            'duplicates' => 'create',
            'memberOverrides' => array(2 => $renamed['usr_id'], 3 => $typo['usr_id'])
        ));
        $this->assertSame(2, $result['summary']['create'], $this->messages($result));
        $this->assertTrue($result['rows'][0]['memberChecked']);
        $this->assertStringContainsString('assigned to this row by hand', $this->messages($result));
        $this->assertSame(
            array((string) $renamed['usr_id'], (string) $typo['usr_id']),
            array_map('strval', $this->getDatabase()->queryPrepared(
                'SELECT rqa_user_id FROM ' . RequirementsTables::activities() . ' ORDER BY rqa_user_id',
                array()
            )->fetchAll(PDO::FETCH_COLUMN))
        );
    }

    /**
     * Only a member of the organization can be assigned by hand.
     */
    public function testAMemberAssignedByHandMustBelongToTheOrganization(): void
    {
        $outsider = $this->fixture->createAndSaveUser('req_imp_outsider', 'req_imp_outsider@example.local', 0);

        $result = $this->import($this->csv(array(
            array('first_name', 'last_name', 'title', 'begin_date'),
            array('Otto', 'Outsider', 'First aid', '2026-03-01')
        )), array('memberOverrides' => array(2 => (int) $outsider['usr_id'])));

        $this->assertSame(1, $result['summary']['error']);
        $this->assertStringContainsString('no member of this organization', $this->messages($result));
        $this->assertSame(0, $this->countActivities());
    }

    /**
     * Of two members of one name, the member number of one of them says which is meant.
     */
    public function testASharedNameIsSettledByTheMemberNumberOfOneOfThem(): void
    {
        $first = $this->createMember('req_imp_settled_a');
        $second = $this->createMember('req_imp_settled_b');
        foreach (array($first['usr_id'], $second['usr_id']) as $userId) {
            $this->nameMember($userId, 'Sam', 'Settled');
        }
        $this->setProfileValue($second['usr_id'], 'EMAIL', 'second@example.local');

        $result = $this->import($this->csv(array(
            array('first_name', 'last_name', 'profile_email', 'title', 'begin_date'),
            array('Sam', 'Settled', 'second@example.local', 'First aid', '2026-03-01')
        )));

        $this->assertSame(1, $result['summary']['create'], $this->messages($result));
        $this->assertStringContainsString('names one of them', $this->messages($result));
        $this->assertSame(1, (int) $this->getDatabase()->queryPrepared(
            'SELECT COUNT(*) FROM ' . RequirementsTables::activities() . ' WHERE rqa_user_id = ?',
            array($second['usr_id'])
        )->fetchColumn());
    }

    public function testAProfileFieldThatDoesNotExistIsRefusedWithTheMapping(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('profile_no_such_field');

        $this->import($this->csv(array(
            array('profile_no_such_field', 'title', 'begin_date'),
            array('4711', 'First aid', '2026-03-01')
        )));
    }

    private function setProfileValue(int $userId, string $field, string $value): void
    {
        global $gProfileFields;

        $this->getDatabase()->queryPrepared(
            'INSERT INTO ' . TBL_USER_DATA . ' (usd_usr_id, usd_usf_id, usd_value) VALUES (?, ?, ?)',
            array($userId, (int) $gProfileFields->getProperty($field, 'usf_id'), $value)
        );
    }

    private function import(
        string $file,
        array $options = array(),
        array $assignments = array(),
        string $worksheet = ''
    ): array {
        $service = new ImportService($this->getDatabase());
        $rows = $service->readFile($file, 'AUTO', '', '', 'AUTO', $worksheet);

        return $service->import(
            $rows,
            $service->resolveMapping($rows, $assignments),
            array_merge(array('duplicates' => 'create'), $options)
        );
    }

    /**
     * @param array<int,array<int,mixed>> $rows
     */
    private function csv(array $rows): string
    {
        $lines = array();
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn(mixed $value): string => '"' . str_replace('"', '""', (string) $value) . '"',
                $row
            ));
        }

        return $this->write(implode("\n", $lines) . "\n", 'csv');
    }

    /**
     * Writes a workbook to a temporary file.
     *
     * @param array<string,array<int,array<int,mixed>>> $sheets the rows of each worksheet, keyed by the worksheet name
     * @param string $extension 'xlsx' for a plain workbook, or 'xlsm' for one that carries a VBA part like a
     *                          workbook with macros saved by Excel
     * @param array<int,string> $hidden the names of the worksheets to hide; the first worksheet stays the
     *                          active one, whether it is hidden or not
     * @return string the path of the written file
     */
    private function xlsx(array $sheets, string $extension = 'xlsx', array $hidden = array()): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        foreach ($sheets as $name => $rows) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($name);
            foreach ($rows as $rowIndex => $row) {
                foreach ($row as $columnIndex => $value) {
                    // setValueExplicit() would need a type per cell; what matters here is that a
                    // formula stays a formula in the file, which is what the reader then sees.
                    $sheet->getCell(array($columnIndex + 1, $rowIndex + 1))->setValue($value);
                }
            }
            if (in_array($name, $hidden, true)) {
                $sheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
            }
        }
        $spreadsheet->setActiveSheetIndex(0);

        if ($extension === 'xlsm') {
            // The writer only stores these bytes as xl/vbaProject.bin; nothing ever runs them.
            $spreadsheet->setMacrosCode('not a real VBA project');
        }

        $path = $this->reserve($extension);
        (new XlsxWriter($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function write(string $content, string $extension): string
    {
        $path = $this->reserve($extension);
        file_put_contents($path, $content);

        return $path;
    }

    private function reserve(string $extension): string
    {
        $path = sys_get_temp_dir() . '/req_import_' . uniqid('', true) . '.' . $extension;
        $this->temporaryFiles[] = $path;

        return $path;
    }

    /**
     * A user who was a member of the current organization for a while and has left it since.
     *
     * @param string $login the login name of the new user
     * @param string $begin the first day of the membership (Y-m-d)
     * @param string $end the end of the membership (Y-m-d), in the past
     * @return int the ID of the user
     */
    private function createFormerMember(string $login, string $begin, string $end): int
    {
        $orgId = (int) $GLOBALS['gCurrentOrgId'];
        $user = $this->fixture->createAndSaveUser($login, $login . '@example.local', $orgId);
        $role = $this->fixture->createAndSaveRole('Role ' . $login, $orgId);
        $this->fixture->assignUserToRolePeriod((int) $user['usr_id'], (int) $role['rol_id'], $begin, $end);

        return (int) $user['usr_id'];
    }

    private function nameMember(int $userId, string $first, string $last): void
    {
        global $gProfileFields;

        foreach (array('FIRST_NAME' => $first, 'LAST_NAME' => $last) as $field => $value) {
            $usfId = (int) $gProfileFields->getProperty($field, 'usf_id');
            $this->getDatabase()->queryPrepared(
                'DELETE FROM ' . TBL_USER_DATA . ' WHERE usd_usr_id = ? AND usd_usf_id = ?',
                array($userId, $usfId)
            );
            $this->getDatabase()->queryPrepared(
                'INSERT INTO ' . TBL_USER_DATA . ' (usd_usr_id, usd_usf_id, usd_value) VALUES (?, ?, ?)',
                array($userId, $usfId, $value)
            );
        }
    }

    private function countActivities(): int
    {
        return (int) $this->getDatabase()->queryPrepared(
            'SELECT COUNT(*) FROM ' . RequirementsTables::activities(),
            array()
        )->fetchColumn();
    }

    /**
     * @return array<string,int>
     */
    private function tableCounts(): array
    {
        $counts = array();
        foreach (array(
            RequirementsTables::activities(),
            RequirementsTables::activityCredits(),
            RequirementsTables::providers(),
            RequirementsTables::requirementTypes()
        ) as $table) {
            $counts[$table] = (int) $this->getDatabase()
                ->queryPrepared('SELECT COUNT(*) FROM ' . $table, array())->fetchColumn();
        }

        return $counts;
    }

    /**
     * Every message the import produced, so a failing assertion says why rather than only that.
     *
     * @param array{rows:array<int,array<string,mixed>>} $result
     */
    private function messages(array $result): string
    {
        $messages = array();
        foreach ($result['rows'] as $row) {
            foreach ($row['messages'] as $message) {
                $messages[] = 'row ' . $row['row'] . ': ' . $message;
            }
        }

        return implode("\n", $messages);
    }
}
