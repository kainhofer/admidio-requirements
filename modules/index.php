<?php
/**
 ***********************************************************************************************
 * Requirements plugin - main page: the fulfilment overview and the activity list, plus the
 * activity edit form.
 *
 * Parameters:
 * mode        : list (default) | data | export | edit | save | submit | delete | file-upload
 *               | view (read-only pop-up for a reviewer) | review | review-save | review-withdraw
 *               (the member's review actions; action: submit-activity, submit-period, share,
 *               rereview, resubmit; review: UUID of a review)
 * uuid        : UUID of the activity for edit / save / delete
 * query       : free-text filter for the activity list
 * requirement : UUID of the requirement type whose credits the list shows
 * period      : credited period the list is narrowed to, for one bar of the overview
 * period_to   : last credited period of a renewal cycle, for a bar of a recurring requirement
 * overview    : how many pages the fulfilment overview is moved back into the past
 * user        : UUID of the member the list is narrowed to; administrators only
 *
 * mode=data is the server-side DataTables endpoint of the activity table. Besides the DataTables
 * parameters (draw, start, length, order, columns) it takes the filter bar: provider (UUID), credited_from,
 * credited_to (the first and last day of the credited periods), group (period | requirement | provider | begin | end | certificate) and granularity
 * (year | quarter | month) for the date groups. mode=export takes the same filters and sends the
 * list as an Excel file in the importer's layout, with format=pdf as one PDF (table and certificates),
 * with certificates=1 as a ZIP of that file and the
 * certificates, which the import wizard reads back.
 *
 * @copyright Reinhold Kainhofer
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Utils\SecurityUtils;
use AdmidioPlugin\Requirements\Entity\Activity;
use AdmidioPlugin\Requirements\Entity\ActivityFile;
use AdmidioPlugin\Requirements\Entity\RequirementType;
use AdmidioPlugin\Requirements\Entity\Review;
use AdmidioPlugin\Requirements\Presenter\ReviewPresenter;
use AdmidioPlugin\Requirements\Service\ReviewService;
use AdmidioPlugin\Requirements\Presenter\ActivityPresenter;
use AdmidioPlugin\Requirements\RequirementsPlugin;
use AdmidioPlugin\Requirements\Service\ActivityService;
use AdmidioPlugin\Requirements\Service\ActivityFileService;
use AdmidioPlugin\Requirements\Service\RequirementTypeService;

try {
    require_once(__DIR__ . '/../../../system/common.php');
    require(__DIR__ . '/../../../system/login_valid.php');

    $getMode = admFuncVariableIsValid($_GET, 'mode', 'string', array(
        'defaultValue' => 'list',
        'validValues' => array('list', 'data', 'export', 'edit', 'save', 'submit', 'delete', 'file-delete', 'file-upload',
            'view', 'review', 'review-save', 'review-withdraw')
    ));
    // No defaultValue here: admFuncVariableIsValid() only returns early for a missing parameter
    // when none is set, otherwise it would validate the empty string against the datatype.
    $getUuid = admFuncVariableIsValid($_GET, 'uuid', 'uuid');
    $getQuery = admFuncVariableIsValid($_GET, 'query', 'string');
    $getRequirement = admFuncVariableIsValid($_GET, 'requirement', 'uuid');
    $getPeriod = admFuncVariableIsValid($_GET, 'period', 'date');
    $getPeriodTo = admFuncVariableIsValid($_GET, 'period_to', 'date');
    // The member the activity list shows: a member's UUID, "all" for every member (administrators
    // only, see ActivityPresenter::resolveListFilter()), or nothing for the user's own activities.
    $getAllMembers = ($_GET['user'] ?? '') === 'all';
    $getUser = $getAllMembers ? '' : admFuncVariableIsValid($_GET, 'user', 'uuid');
    $getFile = admFuncVariableIsValid($_GET, 'file', 'uuid');

    switch ($getMode) {
        case 'list':
            $page = new ActivityPresenter();
            $page->createList(
                $getQuery,
                $getRequirement,
                $getPeriod,
                $getUser,
                $getPeriodTo,
                admFuncVariableIsValid($_GET, 'overview', 'int'),
                $getAllMembers
            );
            $gNavigation->addStartUrl(CURRENT_URL, $page->getHeadline(), 'bi-clipboard-check');
            $page->show();
            break;

        case 'data':
        case 'export':
            $filters = array(
                'requirement' => $getRequirement,
                'period' => $getPeriod,
                'periodTo' => $getPeriodTo,
                'user' => $getUser,
                'allMembers' => $getAllMembers,
                'query' => $getQuery,
                'provider' => admFuncVariableIsValid($_GET, 'provider', 'uuid'),
                'creditedFrom' => admFuncVariableIsValid($_GET, 'credited_from', 'date'),
                'creditedTo' => admFuncVariableIsValid($_GET, 'credited_to', 'date'),
                'group' => admFuncVariableIsValid($_GET, 'group', 'string', array(
                    'validValues' => array('', 'period', 'requirement', 'provider', 'begin', 'end', 'certificate')
                )),
                'granularity' => admFuncVariableIsValid($_GET, 'granularity', 'string', array(
                    'defaultValue' => 'year',
                    'validValues' => array('year', 'quarter', 'month')
                ))
            );
            if ($getMode === 'export') {
                (new ActivityPresenter())->export(
                    $filters,
                    admFuncVariableIsValid($_GET, 'certificates', 'bool'),
                    admFuncVariableIsValid($_GET, 'format', 'string', array(
                        'defaultValue' => 'xlsx',
                        'validValues' => array('xlsx', 'pdf')
                    ))
                );
                break;
            }

            // The column a sort refers to is named by the table's own column list; the service only
            // accepts the names it knows, so anything else in the request is ignored.
            $order = array();
            foreach ((array) ($_GET['order'] ?? array()) as $sort) {
                $index = (int) ($sort['column'] ?? -1);
                $order[] = array((string) ($_GET['columns'][$index]['data'] ?? ''), (string) ($sort['dir'] ?? 'asc'));
            }

            $page = new ActivityPresenter();
            echo json_encode(array_merge(
                array('draw' => admFuncVariableIsValid($_GET, 'draw', 'int', array('requireValue' => true))),
                $page->listData(
                    $filters,
                    $order,
                    admFuncVariableIsValid($_GET, 'start', 'int'),
                    admFuncVariableIsValid($_GET, 'length', 'int', array('defaultValue' => 25))
                )
            ));
            break;

        case 'edit':
            $page = new ActivityPresenter($getUuid);
            $page->createEditForm($getUuid);
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'save':
            $activityService = new ActivityService($gDb);

            $activity = new Activity($gDb);
            if ($getUuid !== '') {
                // Without this an unknown or stale UUID would leave a new record, and the save would
                // quietly create one instead of saying that the activity is gone.
                $activity->readDataByUuid($getUuid);
                if ((int) $activity->getValue('rqa_id') === 0) {
                    throw new Exception('SYS_INVALID_PAGE_VIEW');
                }
            }

            $formValues = $gCurrentSession->getFormObject($_POST['adm_csrf_token'])->validate($_POST);

            $skip = array('rqa_full_day', 'rqa_begin', 'rqa_end');
            $values = array();
            foreach ($formValues as $key => $value) {
                if (str_starts_with($key, 'rqa_') && !in_array($key, $skip, true)) {
                    $values[$key] = $value;
                }
            }

            // Split the two datetime fields back into their date and time columns.
            $fullDay = !empty($formValues['rqa_full_day']);
            $values['rqa_begin_date'] = $formValues['rqa_begin'] ?? '';
            $values['rqa_end_date'] = ($formValues['rqa_end'] ?? '') !== '' ? $formValues['rqa_end'] : null;
            $values['rqa_begin_time'] = ($fullDay || trim((string) ($values['rqa_begin_time'] ?? '')) === '')
                ? null : $values['rqa_begin_time'];
            $values['rqa_end_time'] = ($fullDay || $values['rqa_end_date'] === null
                || trim((string) ($values['rqa_end_time'] ?? '')) === '')
                ? null : $values['rqa_end_time'];

            // "Create new provider" drop-down entry: save without a provider, then hand off to the
            // provider form and return to this activity afterwards.
            $createProvider = ($formValues['rqa_provider_id'] ?? '') === '__new__';
            if ($createProvider) {
                $values['rqa_provider_id'] = null;
            }

            // Collect the per-requirement credit rows the form submitted. The service writes them
            // together with the activity in one transaction.
            $creditInput = array();
            // The member's own requirements are those of the member the activity belongs to.
            $ownerId = (int) $activity->getValue('rqa_user_id') ?: (int) $gCurrentUser->getValue('usr_id');
            foreach ((new RequirementTypeService($gDb))->findTypes('', $ownerId) as $typeRow) {
                $typeId = (int) $typeRow['rqt_id'];
                if (!array_key_exists('credit_' . $typeId, $formValues)) {
                    continue;
                }

                $creditInput[$typeId] = array(
                    'period' => trim((string) ($formValues['period_' . $typeId] ?? '')),
                    'quarter' => trim((string) ($formValues['periodq_' . $typeId] ?? '')),
                    'claimed' => trim((string) $formValues['credit_' . $typeId]) === ''
                        ? null : (float) $formValues['credit_' . $typeId]
                );
            }

            // A part ("thereof in person") has no period control of its own: it is credited to the
            // period of its parent, which is the one of the same activity.
            foreach ((new RequirementTypeService($gDb))->findTypes('', $ownerId) as $typeRow) {
                $partId = (int) $typeRow['rqt_id'];
                $parentId = (int) $typeRow['rqt_parent_id'];
                if ($parentId > 0 && isset($creditInput[$partId])) {
                    $creditInput[$partId]['period'] = $creditInput[$parentId]['period'] ?? '';
                    $creditInput[$partId]['quarter'] = $creditInput[$parentId]['quarter'] ?? '';
                }
            }

            $activityService->saveWithCredits($activity, $values, $creditInput);

            // The certificates are attached only now, because a new activity has no id until the
            // save above gave it one. A rejected file does not undo the activity - it is already
            // committed - so the refusal says so rather than pretending nothing happened.
            $fileError = '';
            // The core file field posts as "userfile[]" whatever its id, like the attachments of
            // the messages module.
            if (ActivityFileService::isEnabled() && isset($_FILES['userfile'])) {
                $fileService = new ActivityFileService($gDb);
                foreach (ActivityFileService::uploadsFrom($_FILES['userfile']) as $upload) {
                    try {
                        $fileService->add($activity, $upload);
                    } catch (Throwable $fileException) {
                        $fileError = $fileException->getMessage();
                        break;
                    }
                }
            }
            if ($fileError !== '') {
                throw new Exception('PLG_REQUIREMENTS_FILES_SAVED_BUT_REJECTED', array($fileError));
            }

            if ($createProvider) {
                $plugin = PluginRegistry::requireEnabled(RequirementsPlugin::ID);
                $activityEditUrl = SecurityUtils::encodeUrl(
                    $plugin->getUrl('index.php'),
                    array('mode' => 'edit', 'uuid' => $activity->getValue('rqa_uuid'))
                );
                echo json_encode(array('status' => 'success', 'url' => SecurityUtils::encodeUrl(
                    $plugin->getUrl('providers.php'),
                    array('mode' => 'edit', 'return' => $activityEditUrl)
                )));
                break;
            }

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'url' => $gNavigation->getUrl()));
            break;

        case 'submit':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            $activity = new Activity($gDb);
            $activity->readDataByUuid($getUuid);
            (new ActivityService($gDb))->submit($activity);
            echo json_encode(array('status' => 'success'));
            break;

        case 'delete':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            $activity = new Activity($gDb);
            $activity->readDataByUuid($getUuid);
            (new ActivityService($gDb))->delete($activity);
            echo json_encode(array('status' => 'success'));
            break;

        case 'view':
            // The read-only pop-up of the review page.
            echo (new ActivityPresenter())->viewHtml($getUuid, $getRequirement);
            break;

        case 'review':
            $page = new ActivityPresenter();
            $page->createReviewForm(
                admFuncVariableIsValid($_GET, 'action', 'string', array('requireValue' => true)),
                $getUuid,
                admFuncVariableIsValid($_GET, 'review', 'uuid'),
                $getRequirement,
                $getPeriod
            );
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'review-save':
            $formValues = $gCurrentSession->getFormObject($_POST['adm_csrf_token'])->validate($_POST);
            $reviewService = new ReviewService($gDb);
            $message = (string) ($formValues['message'] ?? '');
            [$reviewerUser, $reviewerRole] = ReviewPresenter::parseReviewerChoice((string) ($formValues['reviewer'] ?? ''));
            $readActivity = static function () use ($gDb, $getUuid): Activity {
                $activity = new Activity($gDb);
                $activity->readDataByUuid($getUuid);
                if ((int) $activity->getValue('rqa_id') === 0) {
                    throw new Exception('SYS_INVALID_PAGE_VIEW');
                }
                return $activity;
            };
            $readReview = static function () use ($gDb): Review {
                $review = new Review($gDb);
                $review->readDataByUuid(admFuncVariableIsValid($_GET, 'review', 'uuid', array('requireValue' => true)));
                if ((int) $review->getValue('rrv_id') === 0) {
                    throw new Exception('SYS_INVALID_PAGE_VIEW');
                }
                return $review;
            };

            switch (admFuncVariableIsValid($_GET, 'action', 'string', array('requireValue' => true))) {
                case 'submit-activity':
                    $reviewService->submitActivity($readActivity(), $reviewerUser, $reviewerRole, $message);
                    break;
                case 'submit-period':
                    $type = new RequirementType($gDb);
                    $type->readDataByUuid($getRequirement);
                    if ((int) $type->getValue('rqt_id') === 0) {
                        throw new Exception('SYS_INVALID_PAGE_VIEW');
                    }
                    $reviewService->submitPeriod($type, $getPeriod, $reviewerUser, $reviewerRole, $message);
                    break;
                case 'share':
                    $reviewService->share($readReview(), $message);
                    break;
                case 'rereview':
                    $reviewService->requestReReview($readActivity(), $message);
                    break;
                case 'resubmit':
                    if ($getUuid !== '') {
                        $reviewService->resubmit($readActivity(), $message);
                    } else {
                        $reviewService->resubmitReview($readReview(), $message);
                    }
                    break;
                default:
                    throw new Exception('SYS_INVALID_PAGE_VIEW');
            }

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'url' => $gNavigation->getUrl()));
            break;

        case 'review-withdraw':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            $review = new Review($gDb);
            $review->readDataByUuid(admFuncVariableIsValid($_GET, 'review', 'uuid', array('requireValue' => true)));
            if ((int) $review->getValue('rrv_id') === 0) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            (new ReviewService($gDb))->withdraw($review);
            echo json_encode(array('status' => 'success'));
            break;

        case 'file-upload':
            // Certificates dropped onto the files cell of the activity list.
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            $activity = new Activity($gDb);
            $activity->readDataByUuid($getUuid);
            if ((int) $activity->getValue('rqa_id') === 0) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            // add() itself checks that the feature is on and that the activity is editable.
            $fileService = new ActivityFileService($gDb);
            foreach (ActivityFileService::uploadsFrom($_FILES['userfile'] ?? array()) as $upload) {
                $fileService->add($activity, $upload);
            }
            echo json_encode(array('status' => 'success'));
            break;

        case 'file-delete':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            $file = new ActivityFile($gDb);
            $file->readDataByUuid($getFile);
            // OrganizationScope answers a file of another organization the way it answers an
            // unknown one, and the service asks the owning activity whether this user may edit it.
            if ((int) $file->getValue('raf_id') === 0) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            (new ActivityFileService($gDb))->delete($file);
            echo json_encode(array('status' => 'success'));
            break;
    }
} catch (Throwable $e) {
    handleException($e, in_array($getMode ?? '', array('data', 'save', 'submit', 'delete', 'file-delete', 'file-upload',
        'review-save', 'review-withdraw')), ($getMode ?? '') === 'view');
}
