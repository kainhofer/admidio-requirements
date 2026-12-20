<?php
/**
 ***********************************************************************************************
 * Requirements plugin - import wizard: a CSV or spreadsheet of activities and their credits.
 *
 * Parameters:
 * mode : file (default) | read | mapping | map | preview | assign | import | result | problems
 *
 * The four steps of concept §12 alternate between a page and the handler that leaves it. A form in
 * Admidio submits by ajax and expects a URL back, so `read`, `map` and `import` do the work and
 * answer with the address of the next page, and the pages themselves are plain GET requests -
 * which is also what keeps a reload from uploading, or importing, anything a second time.
 *
 * The upload may be a ZIP holding the spreadsheet and the certificate files its `certificates`
 * column names. It is unpacked once, in `read`, and the unpacked files are deleted when the import
 * has run or a new run starts.
 *
 * @copyright Reinhold Kainhofer
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

use Admidio\Components\Entity\Component;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Infrastructure\Utils\PhpIniUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;
use AdmidioPlugin\Requirements\Presenter\ImportPresenter;
use AdmidioPlugin\Requirements\RequirementsPlugin;
use AdmidioPlugin\Requirements\Service\ImportArchive;
use AdmidioPlugin\Requirements\Service\ImportService;

try {
    require_once(__DIR__ . '/../../../system/common.php');
    require(__DIR__ . '/../../../system/login_valid.php');

    $getMode = admFuncVariableIsValid($_GET, 'mode', 'string', array(
        'defaultValue' => 'file',
        'validValues' => array('file', 'read', 'mapping', 'map', 'preview', 'assign', 'import', 'result', 'problems')
    ));

    /**
     * The address of one wizard step.
     */
    $stepUrl = static function (string $mode): string {
        return SecurityUtils::encodeUrl(
            PluginRegistry::requireEnabled(RequirementsPlugin::ID)->getUrl('import.php'),
            array('mode' => $mode)
        );
    };

    /**
     * Forget the wizard state, and delete the certificates of an archive upload with it.
     */
    $forgetState = static function (): void {
        $directory = $_SESSION[ImportPresenter::SESSION_KEY]['archive']['directory'] ?? '';
        if ($directory !== '') {
            ImportArchive::remove($directory);
        }
        unset($_SESSION[ImportPresenter::SESSION_KEY], $_SESSION[ImportPresenter::SESSION_KEY . '_problems']);
    };

    /**
     * Keep the rows of a report that failed, for the download of the problems page.
     *
     * @param array<string,mixed> $result the report of the preview or of the import
     * @param string $fileName the name of the uploaded file
     */
    $keepProblems = static function (array $result, string $fileName) use ($gL10n): void {
        $_SESSION[ImportPresenter::SESSION_KEY . '_problems'] = array(
            'fileName' => $fileName,
            'sheet' => ImportService::problemSheet(
                $result,
                $gL10n->get('SYS_ROW'),
                $gL10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEM_COLUMN')
            )
        );
    };

    switch ($getMode) {
        case 'file':
            if (!PhpIniUtils::isFileUploadEnabled()) {
                throw new Exception('SYS_SERVER_NO_UPLOAD');
            }

            // A new run starts with nothing left of the previous one, so a file that was abandoned
            // halfway cannot be imported later by somebody who reaches a later step by its URL.
            $forgetState();

            $page = new ImportPresenter();
            $page->createFileForm();
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline(), 'bi-upload');
            $page->show();
            break;

        case 'read':
            $formValues = $gCurrentSession->getFormObject($_POST['adm_csrf_token'])->validate($_POST);

            $upload = $_FILES['userfile']['tmp_name'][0] ?? '';
            if (($_FILES['userfile']['error'][0] ?? UPLOAD_ERR_OK) === UPLOAD_ERR_INI_SIZE) {
                throw new Exception('SYS_FILE_TO_LARGE_SERVER', array(ini_get('upload_max_filesize')));
            }
            if ($upload === '') {
                throw new Exception('SYS_FIELD_EMPTY', array('SYS_FILE'));
            }
            if (!is_uploaded_file($upload)) {
                throw new Exception('SYS_FILE_NOT_EXIST');
            }

            $duplicates = (string) ($formValues['duplicates'] ?? '');
            if (!in_array($duplicates, ImportService::DUPLICATE_POLICIES, true)) {
                // REQ-DEC-008: the wizard does not move on without an answer to this one.
                throw new Exception('SYS_FIELD_EMPTY', array('PLG_REQUIREMENTS_IMPORT_DUPLICATES'));
            }

            $forgetState();
            $archive = null;
            if (ImportArchive::isArchiveName((string) ($_FILES['userfile']['name'][0] ?? ''))) {
                $archive = ImportArchive::extract($upload);
                $upload = $archive['spreadsheet'];
            }

            try {
                $rows = (new ImportService($gDb))->readFile(
                    $upload,
                    (string) ($formValues['format'] ?? 'AUTO'),
                    (string) ($formValues['import_coding'] ?? ''),
                    (string) ($formValues['import_separator'] ?? ''),
                    'AUTO',
                    (string) ($formValues['import_sheet'] ?? '')
                );
            } catch (Throwable $readException) {
                if ($archive !== null) {
                    ImportArchive::remove($archive['directory']);
                }
                throw $readException;
            }

            $_SESSION[ImportPresenter::SESSION_KEY] = array(
                'rows' => $rows,
                'fileName' => (string) ($_FILES['userfile']['name'][0] ?? ''),
                'archive' => $archive === null ? null : array(
                    'directory' => $archive['directory'],
                    'files' => $archive['files']
                ),
                'firstRowHeader' => !empty($formValues['first_row_header']),
                'duplicates' => $duplicates,
                'tolerantNames' => !empty($formValues['tolerant_names']),
                'assignments' => array()
            );

            echo json_encode(array('status' => 'success', 'url' => $stepUrl('mapping')));
            break;

        case 'mapping':
            ImportPresenter::state();

            $page = new ImportPresenter();
            $page->createMappingForm();
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'map':
            ImportPresenter::state();
            $formValues = $gCurrentSession->getFormObject($_POST['adm_csrf_token'])->validate($_POST);

            // Only the map_* fields the mapping form registered survive validate(), so what is kept
            // here is exactly the set of columns the page offered.
            $assignments = array();
            foreach ($formValues as $key => $value) {
                if (str_starts_with($key, 'map_member_profile_')) {
                    continue;
                }
                if (str_starts_with($key, 'map_') && trim((string) $value) !== '') {
                    $assignments[substr($key, strlen('map_'))] = trim((string) $value);
                }
            }
            // The profile field and its column are two answers to one question.
            $profileField = trim((string) ($formValues['map_member_profile_field'] ?? ''));
            $profileColumn = trim((string) ($formValues['map_member_profile_column'] ?? ''));
            if ($profileField !== '' && $profileColumn !== '') {
                $assignments[ImportService::PROFILE_FIELD_PREFIX . strtolower($profileField)] = $profileColumn;
            } elseif ($profileField !== '' || $profileColumn !== '') {
                throw new Exception('PLG_REQUIREMENTS_IMPORT_PROFILE_FIELD_INCOMPLETE');
            }
            $_SESSION[ImportPresenter::SESSION_KEY]['assignments'] = $assignments;

            // The mapping is resolved here rather than on the preview page, so a mapping the service
            // refuses is reported on the form the operator is still looking at.
            (new ImportService($gDb))->resolveMapping(
                $_SESSION[ImportPresenter::SESSION_KEY]['rows'],
                $assignments,
                $_SESSION[ImportPresenter::SESSION_KEY]['firstRowHeader'],
                Component::isAdministrable(RequirementsPlugin::ID),
                // The form offered the recognised headings already; what the operator set to
                // "not used" there must not come back through the header.
                false
            );

            echo json_encode(array('status' => 'success', 'url' => $stepUrl('preview')));
            break;

        case 'preview':
            $state = ImportPresenter::state();
            $service = new ImportService($gDb);

            $result = $service->analyse(
                $state['rows'],
                $service->resolveMapping(
                    $state['rows'],
                    $state['assignments'],
                    $state['firstRowHeader'],
                    Component::isAdministrable(RequirementsPlugin::ID),
                    false
                ),
                array(
                    'firstRowHeader' => $state['firstRowHeader'],
                    'duplicates' => $state['duplicates'],
                    'tolerantNames' => $state['tolerantNames'] ?? true,
                    'archive' => $state['archive']['files'] ?? null,
                    'memberOverrides' => $state['memberOverrides'] ?? array()
                )
            );
            $keepProblems($result, (string) ($state['fileName'] ?? ''));

            $page = new ImportPresenter();
            $page->createPreview($result);
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'assign':
            // The members assigned by hand on the preview, by row number. The form offered each row
            // only the members suggested for it, and validate() refuses any other value.
            ImportPresenter::state();
            $formValues = $gCurrentSession->getFormObject($_POST['adm_csrf_token'])->validate($_POST);
            if (!Component::isAdministrable(RequirementsPlugin::ID)) {
                throw new Exception('SYS_NO_RIGHTS');
            }
            foreach ($formValues as $key => $value) {
                if (str_starts_with($key, 'assign_') && (string) $value !== '') {
                    $_SESSION[ImportPresenter::SESSION_KEY]['memberOverrides'][(int) substr($key, strlen('assign_'))] = (int) $value;
                }
            }

            echo json_encode(array('status' => 'success', 'url' => $stepUrl('preview')));
            break;

        case 'import':
            $state = ImportPresenter::state();
            $gCurrentSession->getFormObject($_POST['adm_csrf_token'])->validate($_POST);

            $service = new ImportService($gDb);
            $result = $service->import(
                $state['rows'],
                $service->resolveMapping(
                    $state['rows'],
                    $state['assignments'],
                    $state['firstRowHeader'],
                    Component::isAdministrable(RequirementsPlugin::ID),
                    false
                ),
                array(
                    'firstRowHeader' => $state['firstRowHeader'],
                    'duplicates' => $state['duplicates'],
                    'tolerantNames' => $state['tolerantNames'] ?? true,
                    'archive' => $state['archive']['files'] ?? null,
                    'memberOverrides' => $state['memberOverrides'] ?? array()
                )
            );

            // The file is gone from the session before the result page is offered: leaving it there
            // would let a reload of that page import the same file a second time. The rows that
            // failed stay, for the download the result page offers.
            $forgetState();
            $keepProblems($result, (string) ($state['fileName'] ?? ''));
            $_SESSION[ImportPresenter::SESSION_KEY . '_result'] = $result;

            echo json_encode(array('status' => 'success', 'url' => $stepUrl('result')));
            break;

        case 'result':
            $result = $_SESSION[ImportPresenter::SESSION_KEY . '_result'] ?? null;
            if (!is_array($result)) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            unset($_SESSION[ImportPresenter::SESSION_KEY . '_result']);

            $page = new ImportPresenter();
            $page->createResult($result);
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'problems':
            // The rows that failed in the last preview or import, as a CSV file to correct and
            // import again. Only what this session uploaded is ever in it.
            $problems = $_SESSION[ImportPresenter::SESSION_KEY . '_problems'] ?? null;
            if (!is_array($problems)) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }

            $baseName = pathinfo((string) $problems['fileName'], PATHINFO_FILENAME);
            $fileName = ($baseName !== '' ? $baseName . ' - ' : '')
                . $gL10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEM_COLUMN') . '.csv';
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: ' . FileSystemUtils::getContentDisposition('attachment', $fileName));
            header('Cache-Control: private, no-store');

            // A byte order mark and semicolons, so that a spreadsheet program opens the file with
            // its umlauts and columns intact; the import reads it back as it is.
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            foreach ($problems['sheet'] as $line) {
                fputcsv($output, $line, ';', '"', '');
            }
            fclose($output);
            break;
    }
} catch (Throwable $e) {
    handleException($e, in_array($getMode ?? '', array('read', 'map', 'assign', 'import'), true));
}
