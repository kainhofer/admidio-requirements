<?php
namespace AdmidioPlugin\Requirements\Presenter;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Component\ListActions;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\Users\Entity\User;
use AdmidioPlugin\Requirements\Entity\Activity;
use AdmidioPlugin\Requirements\Entity\RequirementType;
use AdmidioPlugin\Requirements\Service\ActivityExportService;
use AdmidioPlugin\Requirements\Service\ActivityService;
use AdmidioPlugin\Requirements\Service\ActivityFileService;
use AdmidioPlugin\Requirements\Service\FulfilmentService;
use AdmidioPlugin\Requirements\Service\ProviderService;
use AdmidioPlugin\Requirements\Service\RequirementTypeService;
use AdmidioPlugin\Requirements\Service\ReviewNotifier;
use AdmidioPlugin\Requirements\Service\ReviewService;
use AdmidioPlugin\Requirements\Entity\Review;
use AdmidioPlugin\Requirements\RequirementsPlugin;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Activity list (with the fulfilment overview widget on top) and activity edit form.
 */
class ActivityPresenter extends RequirementsPresenter
{
    /** @var array<int,array{submit:bool,reReview:bool,resubmit:bool}> review actions of the activities of a page */
    private array $reviewActionsCache = array();

    /** @var array<string,string> period review actions of the group headings of a page */
    private array $periodActionCache = array();

    /**
     * Give every bar of the fulfilment overview the link to the activities that make it up, which is
     * the answer to "where does this number come from" - the question a bar always raises and never
     * answers on its own. Shared by the activity list and the widget of the overview page.
     *
     * @param array<int,array<string,mixed>> $overview as FulfilmentService::coverageHistoryForUser() returns it
     * @param array<int,array<string,mixed>> $types the requirement types the member sees
     * @param Plugin $plugin the requirements plugin, which builds the address of the activity list
     * @param string $userUuid the member the overview is of, when that is not the current user: the
     *                         links then narrow the list to that member's activities
     * @return array<int,array<string,mixed>>
     */
    public static function linkOverview(array $overview, array $types, Plugin $plugin, string $userUuid = ''): array
    {
        $uuids = array_column($types, 'rqt_uuid', 'rqt_id');
        $parents = array_column($types, 'rqt_parent_id', 'rqt_id');
        $present = array_column($overview, 'typeId');
        foreach ($overview as $i => $requirement) {
            // A part is shown under its parent, indented, once the parent is part of the overview too.
            $parentId = (int) ($parents[$requirement['typeId']] ?? 0);
            $overview[$i]['parentId'] = in_array($parentId, $present, true) ? $parentId : 0;
            $uuid = (string) ($uuids[$requirement['typeId']] ?? '');
            foreach ($requirement['periods'] as $j => $periodRow) {
                $overview[$i]['periods'][$j]['url'] = $uuid === '' || $periodRow['periodReference'] === null
                    ? ''
                    : SecurityUtils::encodeUrl($plugin->getUrl('index.php'), array_filter(array(
                        'mode' => 'list',
                        'requirement' => $uuid,
                        'period' => $periodRow['periodReference'],
                        'period_to' => $periodRow['periodTo'] ?? '',
                        'user' => $userUuid
                    ), static fn($value): bool => $value !== ''));
            }
        }

        // A part has the period of its parent, so it has no period heading of its own: its row sits
        // directly under the parent's, with its name in the name column and a bar for each period
        // of the parent.
        $ordered = array();
        foreach ($overview as $requirement) {
            if ($requirement['parentId'] > 0) {
                continue;
            }
            $parts = array_values(array_filter(
                $overview,
                static fn(array $part): bool => $part['parentId'] === $requirement['typeId']
            ));
            foreach ($requirement['periods'] as $j => $periodRow) {
                $requirement['periods'][$j]['parts'] = array();
                foreach ($parts as $part) {
                    $match = null;
                    foreach ($part['periods'] as $partPeriod) {
                        if ($partPeriod['periodReference'] !== null
                            && $partPeriod['periodReference'] === $periodRow['periodReference']) {
                            $match = $partPeriod;
                            break;
                        }
                    }
                    $requirement['periods'][$j]['parts'][] = array(
                        'name' => $part['shortName'] !== '' ? $part['shortName'] : $part['requirement'],
                        'period' => $match
                    );
                }
            }
            $requirement['partNames'] = array_map(
                static fn(array $part): string => $part['shortName'] !== '' ? $part['shortName'] : $part['requirement'],
                $parts
            );
            $ordered[] = $requirement;
        }
        return $ordered;
    }

    private static function currentUserId(): int
    {
        return (int) $GLOBALS['gCurrentUser']->getValue('usr_id');
    }

    /**
     * Requirement types that should have a credit input on the edit form: every active type plus
     * every type this activity already carries a credit for. The member's own requirements are
     * those of the member the activity belongs to, and somebody else editing it - an administrator -
     * sees only those of them the activity already carries a credit for.
     *
     * @return array<int,array<string,mixed>>
     */
    private function creditableTypes(array $existingCredits, int $ownerId): array
    {
        global $gDb;

        $types = array();
        foreach ((new RequirementTypeService($gDb))->findTypes('', $ownerId) as $type) {
            $credited = array_key_exists((int) $type['rqt_id'], $existingCredits);
            $foreign = (int) $type['rqt_usr_id'] > 0 && $ownerId !== self::currentUserId();
            if ($credited || ((bool) $type['rqt_active'] && !$foreign)) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * The columns of the activity table in display order, as key, label, whether a member sees it
     * before choosing their own columns, and whether it sorts. The key is the column's name for
     * DataTables and the field of a row in listData().
     *
     * @return array<int,array{key:string,label:string,visible:bool,sortable:bool}>
     */
    private function listColumns(): array
    {
        global $gDb, $gL10n;

        $columns = array(
            array('key' => 'period', 'label' => $gL10n->get('PLG_REQUIREMENTS_CREDITED_PERIOD'), 'visible' => true),
            array('key' => 'date', 'label' => $gL10n->get('SYS_DATE'), 'visible' => true),
            array('key' => 'title', 'label' => $gL10n->get('SYS_TITLE'), 'visible' => true),
            // With a single requirement type the column would say the same thing on every row.
            array('key' => 'requirement', 'label' => $gL10n->get('PLG_REQUIREMENTS_REQUIREMENT_TYPE'),
                'visible' => count((new RequirementTypeService($gDb))->findTypes('', self::currentUserId())) > 1),
            array('key' => 'credits', 'label' => $gL10n->get('PLG_REQUIREMENTS_CREDITS'), 'visible' => true),
            array('key' => 'provider', 'label' => $gL10n->get('PLG_REQUIREMENTS_PROVIDER'), 'visible' => true)
        );
        if ($this->isAdmin()) {
            $columns[] = array('key' => 'member', 'label' => $gL10n->get('SYS_MEMBER'), 'visible' => true);
        }
        $columns[] = array('key' => 'attendance', 'label' => $gL10n->get('PLG_REQUIREMENTS_ATTENDANCE'), 'visible' => false);
        $columns[] = array('key' => 'certificate', 'label' => $gL10n->get('PLG_REQUIREMENTS_CERTIFICATE_DATE'), 'visible' => false);
        if (ActivityFileService::isEnabled()) {
            $columns[] = array('key' => 'files', 'label' => $gL10n->get('PLG_REQUIREMENTS_FILES'), 'visible' => true);
        }

        foreach ($columns as $i => $column) {
            $columns[$i]['sortable'] = $column['key'] !== 'files';
        }
        return $columns;
    }

    /**
     * The narrowing a link to the list may carry, resolved: the requirement, the member and the
     * credited period. Shared by the page, which prints what it is narrowed to, and by listData(),
     * which applies it - so the two cannot disagree about an unknown UUID.
     *
     * The list shows the user's own activities unless an administrator chooses otherwise: another
     * member, or all members at once. Administrators manage the activities of others when they
     * import or correct them, but their own activities are what the page is about for them as well.
     *
     * @param string $requirementUuid the requirement the list is narrowed to, '' for all of them
     * @param string $period a day of the credited period the list is narrowed to, '' for none
     * @param string $userUuid the member whose activities an administrator wants to see, '' for their own
     * @param string $periodTo the end of a renewal cycle, '' for an open end or no period
     * @param bool $allMembers whether an administrator wants to see the activities of all members
     * @return array{type:?array,userId:?int,userName:string,periodRange:?array,periodLabel:string}
     *     userId is null only when an administrator chose all members
     * @throws Exception
     */
    private function resolveListFilter(
        string $requirementUuid,
        string $period,
        string $userUuid,
        string $periodTo = '',
        bool $allMembers = false
    ): array {
        global $gDb, $gProfileFields, $gSettingsManager;

        // Administrators arrive here from a row of the review roster or of the contact list, which
        // ask for the activities of one member, or choose a member in the filter bar. A normal member
        // never gets past the record check in findActivityRows(), so the parameter is only resolved
        // for an administrator in the first place. A member the list may not name falls back to the
        // user's own activities.
        $userId = $allMembers && $this->isAdmin() ? null : self::currentUserId();
        $userName = '';
        if ($userUuid !== '' && $this->isAdmin()) {
            $filterUser = new User($gDb, $gProfileFields);
            $filterUser->readDataByUuid($userUuid);
            $candidateId = (int) $filterUser->getValue('usr_id');
            // Not isMemberOfOrganization() on its own: the review links to members who have left the
            // role, and they still have the activities it sent us here to look at. isKnownMember()
            // is that population, and it keeps a name from another organization off the page.
            if ($candidateId > 0 && (new ActivityService($gDb))->isKnownMember($candidateId)) {
                $userId = $candidateId;
                $userName = $filterUser->readableName();
            }
        }

        // The requirement may be one of the personal requirements of the member the list shows.
        $selectedType = null;
        if ($requirementUuid !== '') {
            foreach ((new RequirementTypeService($gDb))->findTypes('', $userId ?? self::currentUserId()) as $t) {
                if ($t['rqt_uuid'] === $requirementUuid) {
                    $selectedType = $t;
                    break;
                }
            }
        }

        // A period narrows the list to the activities that made up one bar of the overview. It only
        // means anything together with a requirement, and it is normalised so that a link built from
        // any day of the period finds the same contributions.
        $periodRange = null;
        $periodLabel = '';
        if ($period !== '' && $selectedType !== null) {
            $typeEntity = new RequirementType($gDb);
            $typeEntity->setArray($selectedType);
            try {
                // A recurring requirement has no calendar period: its bar is a renewal cycle, and the
                // link names the contributions of that cycle directly. An open end is the cycle under
                // way, which takes every contribution from its start on.
                if ((string) $typeEntity->getValue('rqt_period_anchor') === 'last_fulfilment') {
                    $format = $gSettingsManager->getString('system_date');
                    $from = new \DateTimeImmutable($period);
                    $periodRange = array($period, $periodTo === '' ? '9999-12-31' : $periodTo);
                    $periodLabel = $from->format($format) . ' – '
                        . ($periodTo === '' ? '' : (new \DateTimeImmutable($periodTo))->format($format));
                    return array(
                        'type' => $selectedType,
                        'userId' => $userId,
                        'userName' => $userName,
                        'periodRange' => $periodRange,
                        'periodLabel' => $periodLabel
                    );
                }
                // The link carries the unit the period opens in; the period itself may be a rolling
                // window of several units, so the filter is the whole window and the label says so.
                $opens = FulfilmentService::normalizePeriodReference($typeEntity, $period);
                [$windowStart, $windowEnd, $periodLabel] = FulfilmentService::periodFor(
                    $typeEntity,
                    new \DateTimeImmutable($opens)
                );
                $periodRange = array($windowStart->format('Y-m-d'), $windowEnd->format('Y-m-d'));
            } catch (Exception) {
                $periodRange = null;
                $periodLabel = '';
            }
        }

        return array(
            'type' => $selectedType,
            'userId' => $userId,
            'userName' => $userName,
            'periodRange' => $periodRange,
            'periodLabel' => $periodLabel
        );
    }

    /**
     * The activity page: the fulfilment overview, the filter bar and an empty table that DataTables
     * fills page by page from `index.php?mode=data`, which is listData().
     *
     * @throws Exception|\Smarty\Exception
     */
    public function createList(
        string $query = '',
        string $requirementUuid = '',
        string $period = '',
        string $userUuid = '',
        string $periodTo = '',
        int $overviewOffset = 0,
        bool $allMembers = false
    ): void {
        global $gDb, $gL10n, $gCurrentUser;

        $this->setHtmlID('adm_requirements_activities');
        $this->setHeadline($gL10n->get('PLG_REQUIREMENTS_ACTIVITIES'));

        $userId = (int) $gCurrentUser->getValue('usr_id');
        $isAdmin = $this->isAdmin();
        $fulfilment = new FulfilmentService($gDb);
        $filter = $this->resolveListFilter($requirementUuid, $period, $userUuid, $periodTo, $allMembers);
        // The member whose requirements the page is about: the one the list shows, or the user's
        // own when it shows all members.
        $viewedUserId = $filter['userId'] ?? $userId;
        $allTypes = (new RequirementTypeService($gDb))->findTypes('', $viewedUserId);

        // Each part follows its parent, indented, as in the list of requirements.
        $typeOptions = array();
        $typeIds = array_map(static fn(array $t): int => (int) $t['rqt_id'], $allTypes);
        foreach (RequirementTypeService::inHierarchyOrder($allTypes) as $t) {
            $typeOptions[] = array(
                'uuid' => $t['rqt_uuid'],
                'name' => SecurityUtils::encodeHTML((string) $t['rqt_name']),
                'isPart' => in_array((int) $t['rqt_parent_id'], $typeIds, true),
                'selected' => $filter['type'] !== null && $t['rqt_uuid'] === $filter['type']['rqt_uuid']
            );
        }
        $providerOptions = array();
        foreach ((new ProviderService($gDb))->findVisible() as $provider) {
            $providerOptions[] = array(
                'uuid' => $provider['rqp_uuid'],
                'name' => SecurityUtils::encodeHTML((string) $provider['rqp_name'])
            );
        }
        // The credited-period selection: whole years, plus - where the page was opened from a bar of
        // the overview whose period is a quarter, a month or a renewal cycle - an entry for exactly
        // that period, selected. The bar and the dropdowns are thereby one and the same filter.
        $fromOptions = array();
        $toOptions = array();
        $range = (new ActivityService($gDb))->creditedYearRange();
        if ($range !== null) {
            for ($year = max($range[1], (int) date('Y')); $year >= $range[0]; $year--) {
                $fromOptions[] = array('value' => $year . '-01-01', 'label' => (string) $year, 'selected' => false);
                $toOptions[] = array('value' => $year . '-12-31', 'label' => (string) $year, 'selected' => false);
            }
        }
        if ($filter['periodRange'] !== null) {
            $select = static function (array $options, string $bound, string $label): array {
                // An open end of a renewal cycle is no bound at all.
                if ($bound === '9999-12-31') {
                    return $options;
                }
                $found = false;
                foreach ($options as $i => $option) {
                    if ($option['value'] === $bound) {
                        $options[$i]['selected'] = $found = true;
                    }
                }
                if (!$found) {
                    array_unshift($options, array('value' => $bound, 'label' => $label, 'selected' => true));
                }
                return $options;
            };
            $fromOptions = $select($fromOptions, $filter['periodRange'][0], $filter['periodLabel']);
            $toOptions = $select($toOptions, $filter['periodRange'][1], $filter['periodLabel']);
        }
        $this->assignSmartyVariable('periodFromOptions', $fromOptions);
        $this->assignSmartyVariable('periodToOptions', $toOptions);
        $this->assignSmartyVariable('query', $query);
        $this->assignSmartyVariable('typeOptions', $typeOptions);
        $this->assignSmartyVariable('providerOptions', $providerOptions);
        $this->assignSmartyVariable('searchPlaceholder', $gL10n->get('PLG_REQUIREMENTS_SEARCH_ACTIVITIES'));

        // Creating and importing share one button: it creates an activity, its menu offers both.
        // A core that has no split buttons shows it as a menu alone, whose first entry is the button's.
        $addLabel = $gL10n->get('SYS_CREATE_VAR', array($gL10n->get('PLG_REQUIREMENTS_ACTIVITY')));
        $addUrl = $this->pageUrl('index.php', array('mode' => 'edit'));
        $this->addPageFunctionsMenuItem('menu_item_requirements_activity_add', $addLabel, $addUrl, 'bi-plus-circle-fill');
        $this->addPageFunctionsMenuItem('menu_item_requirements_activity_create', $addLabel, $addUrl,
            'bi-plus-circle-fill', 'menu_item_requirements_activity_add');
        // A member may import their own activities; the import assigns them server-side (§12).
        $this->addPageFunctionsMenuItem('menu_item_requirements_import', $gL10n->get('PLG_REQUIREMENTS_IMPORT'),
            $this->pageUrl('import.php'), 'bi-upload', 'menu_item_requirements_activity_add');

        if (ReviewPresenter::mayOpen()) {
            $this->addPageFunctionsMenuItem('menu_item_requirements_review',
                $gL10n->get('PLG_REQUIREMENTS_REVIEW'), $this->pageUrl('review.php'), 'bi-clipboard-data');
        }
        // The setup of the plugin in one button: the settings, and in its menu the requirements and
        // the providers as well. A member only reads the requirements, so they keep a button of their own.
        if ($isAdmin) {
            $this->addSettingsMenuItem();
            $this->addSettingsMenuItem('menu_item_requirements_settings_open', 'menu_item_requirements_settings');
            $parent = 'menu_item_requirements_settings';
        } else {
            $parent = '';
        }
        $this->addPageFunctionsMenuItem('menu_item_requirements_rules', $gL10n->get('PLG_REQUIREMENTS_NAME'),
            $this->pageUrl('rules.php'), 'bi-list-check', $parent);
        if ($isAdmin) {
            $this->addPageFunctionsMenuItem('menu_item_requirements_providers', $gL10n->get('PLG_REQUIREMENTS_PROVIDERS'),
                $this->pageUrl('providers.php'), 'bi-shop', 'menu_item_requirements_settings');
        }
        // Core shows the entry to whoever may read the tables: administrators all of it, a member
        // with a core that lets them read their own changes (see plugin.php) the trail of those.
        $this->addHistoryMenuItem('activities', array('req_activities', 'req_activity_credits', 'req_activity_files'));

        // What the member choice of the filter bar sends: '' for the user's own activities, "all",
        // or the UUID of another member.
        $memberValue = match (true) {
            $filter['userId'] === null => 'all',
            $filter['userId'] === $userId => '',
            default => $userUuid
        };
        $memberOptions = array();
        if ($isAdmin) {
            $ownUuid = (string) $gCurrentUser->getValue('usr_uuid');
            foreach ((new ActivityService($gDb))->membersWithActivities() as $member) {
                if ($member['uuid'] !== $ownUuid) {
                    $memberOptions[] = array(
                        'value' => $member['uuid'],
                        'name' => SecurityUtils::encodeHTML($member['name']),
                        'selected' => $member['uuid'] === $memberValue
                    );
                }
            }
            // A member reached through a link of the review roster may have no activities yet.
            if ($memberValue !== '' && $memberValue !== 'all'
                && !in_array($memberValue, array_column($memberOptions, 'value'), true)) {
                array_unshift($memberOptions, array(
                    'value' => $memberValue,
                    'name' => SecurityUtils::encodeHTML($filter['userName']),
                    'selected' => true
                ));
            }
        }
        $this->assignSmartyVariable('memberOptions', $memberOptions);
        $this->assignSmartyVariable('memberValue', $memberValue);
        $this->assignSmartyVariable('mayChooseMember', $isAdmin);

        // Fulfilment overview bars — running + N previous periods, applicable requirements only.
        $previousPeriods = (int) (RequirementsPlugin::setting(RequirementsPlugin::SETTING_OVERVIEW_PREVIOUS_YEARS) ?? 4);
        $overviewOffset = max(0, $overviewOffset);
        $overview = $fulfilment->coverageHistoryForUser($viewedUserId, $previousPeriods, $overviewOffset);
        $hasEarlier = in_array(true, array_column($overview, 'hasEarlier'), true);
        $overview = self::linkOverview($overview, $allTypes, $this->plugin, $viewedUserId === $userId ? '' : $memberValue);
        $this->assignSmartyVariable('overview', $overview);
        $this->assignSmartyVariable('overviewMember', $viewedUserId === $userId ? '' : SecurityUtils::encodeHTML($filter['userName']));
        // Paging through the overview keeps whatever narrows the list below it.
        $overviewUrl = fn(int $offset): string => $this->pageUrl('index.php', array_filter(array(
            'mode' => 'list',
            'query' => $query,
            'requirement' => $requirementUuid,
            'period' => $period,
            'period_to' => $periodTo,
            'user' => $memberValue,
            'overview' => $offset
        ), static fn($value): bool => $value !== '' && $value !== 0));
        $this->assignSmartyVariable('overviewEarlierUrl', $hasEarlier ? $overviewUrl($overviewOffset + 1) : '');
        $this->assignSmartyVariable('overviewLaterUrl', $overviewOffset > 0 ? $overviewUrl($overviewOffset - 1) : '');
        // What the member is asked to do about reviews, or has under way.
        $this->assignSmartyVariable('reviewAgenda', $this->reviewAgenda($userId));

        // Say so rather than silently hiding the card when nothing applies to this member.
        $this->assignSmartyVariable(
            'overviewHint',
            $overview === array() && $allTypes !== array()
                ? ($viewedUserId === $userId
                    ? $gL10n->get('PLG_REQUIREMENTS_OVERVIEW_NONE')
                    : $gL10n->get('PLG_REQUIREMENTS_OVERVIEW_NONE_OF', array(SecurityUtils::encodeHTML($filter['userName']))))
                : ''
        );

        $columns = $this->listColumns();
        $this->assignSmartyVariable('columns', $columns);
        $this->assignSmartyVariable('filesEnabled', ActivityFileService::isEnabled());
        $this->assignSmartyVariable('groupOptions', array(
            '' => $gL10n->get('SYS_NONE'),
            'period' => $gL10n->get('PLG_REQUIREMENTS_CREDITED_PERIOD'),
            'requirement' => $gL10n->get('PLG_REQUIREMENTS_REQUIREMENT_TYPE'),
            'provider' => $gL10n->get('PLG_REQUIREMENTS_PROVIDER'),
            'begin' => $gL10n->get('PLG_REQUIREMENTS_BEGIN_DATE'),
            'end' => $gL10n->get('PLG_REQUIREMENTS_END_DATE'),
            'certificate' => $gL10n->get('PLG_REQUIREMENTS_CERTIFICATE_DATE')
        ));
        $this->assignSmartyVariable('granularityOptions', array(
            'year' => $gL10n->get('PLG_REQUIREMENTS_PERIOD_YEAR'),
            'quarter' => $gL10n->get('PLG_REQUIREMENTS_PERIOD_QUARTER'),
            'month' => $gL10n->get('SYS_MONTH')
        ));

        $this->addJavascriptFile(ADMIDIO_URL . FOLDER_LIBS . '/datatables/datatables.js');
        $this->addCssFile(ADMIDIO_URL . FOLDER_LIBS . '/datatables/datatables.css');
        $langCode = $gL10n->getLanguageIsoCode() ?: 'en';
        $config = array(
            'dataUrl' => $this->pageUrl('index.php', array('mode' => 'data')),
            'uploadUrl' => $this->pageUrl('index.php', array('mode' => 'file-upload')),
            'uploadFailed' => $gL10n->get('SYS_ERROR'),
            'csrfToken' => $GLOBALS['gCurrentSession']->getCsrfToken(),
            'exportUrl' => $this->pageUrl('index.php', array('mode' => 'export')),
            // Changing the requirement while a period from the overview narrows the list starts over
            // from the page: the period belongs to the requirement it was chosen for.
            'listUrl' => $this->pageUrl('index.php', array('mode' => 'list', 'user' => $memberValue)),
            'baseUrl' => $this->pageUrl('index.php', array('mode' => 'list')),
            'languageUrl' => ADMIDIO_URL . FOLDER_LIBS . '/datatables/language/datatables.' . $langCode . '.json',
            'emptyTable' => $gL10n->get('SYS_NO_ENTRIES'),
            'allLabel' => $gL10n->get('SYS_ALL'),
            'user' => $memberValue,
            'columns' => array_map(
                static fn(array $c): array => array('key' => $c['key'], 'sortable' => $c['sortable']),
                $columns
            ),
            'hiddenByDefault' => array_values(array_map(
                static fn(array $c): string => $c['key'],
                array_filter($columns, static fn(array $c): bool => !$c['visible'])
            ))
        );

        // Submitting or deleting an activity changes the overview as well as the row, so the page is
        // redrawn rather than letting callUrlHideElement() fade a row out.
        $this->addJavascript('function admReqReloadPage() { window.location.reload(); }');
        $this->addJavascript('
            const admReqConfig = ' . json_encode($config) . ';
            const admReqStoreKey = "admReqActivitiesList";
            let admReqState = {};
            try {
                admReqState = JSON.parse(window.localStorage.getItem(admReqStoreKey)) || {};
            } catch (e) {
                admReqState = {};
            }
            function admReqSaveState() {
                try {
                    window.localStorage.setItem(admReqStoreKey, JSON.stringify(admReqState));
                } catch (e) {
                    // Private windows refuse the storage; the choice then lasts for this page only.
                }
            }
            let admReqHidden = Array.isArray(admReqState.hidden) ? admReqState.hidden : admReqConfig.hiddenByDefault;
            // Grouped by the credited period until the viewer chooses otherwise: the period is what
            // a requirement is fulfilled in, so it is the first question the list answers.
            $("#adm_req_group").val(typeof admReqState.group === "string" ? admReqState.group : "period");
            if (typeof admReqState.granularity === "string") { $("#adm_req_granularity").val(admReqState.granularity); }
            function admReqToggleGranularity() {
                $("#adm_req_granularity_wrap").toggle(["begin", "end", "certificate"].indexOf($("#adm_req_group").val()) >= 0);
            }
            admReqToggleGranularity();
            $(".adm-req-col-toggle").each(function () {
                $(this).prop("checked", admReqHidden.indexOf($(this).data("column")) < 0);
            });
            // A column that only repeats the heading of its group is left out while the table is
            // grouped by it. A date group is a year, quarter or month, so the day stays in its column.
            // The requirement column stays: it holds the parts of the requirement, in the rows and in
            // the heading.
            const admReqGroupColumns = { period: "period", provider: "provider" };
            function admReqShown(key) {
                return admReqHidden.indexOf(key) < 0 && admReqGroupColumns[$("#adm_req_group").val()] !== key;
            }
            // A heading row per group: its label across the columns before Credits, the total of the
            // group under Credits, and an empty cell for the rest. Without a Credits column on show
            // the total goes to the right end of the label.
            function admReqGroupHeadings(api) {
                $("#adm_req_activities_table tbody tr.admidio-group-heading").remove();
                if ($("#adm_req_group").val() === "") {
                    return;
                }
                const responsive = typeof api.columns().responsiveHidden === "function"
                    ? api.columns().responsiveHidden().toArray() : null;
                const shown = [];
                api.columns().every(function (i) {
                    if (this.visible() && (responsive === null || responsive[i])) {
                        shown.push(this.dataSrc());
                    }
                });
                const creditsAt = shown.indexOf("credits");
                const requirementAt = shown.indexOf("requirement");
                // The total takes the classes of the Credits cells, and with them their alignment.
                const creditsClass = creditsAt > 0
                    ? ($(api.column("credits:name").nodes()).first().attr("class") || "") : "";
                const rows = api.rows({ page: "current" }).nodes();
                let last = null;
                api.rows({ page: "current" }).data().each(function (row, i) {
                    if (row.group === last) {
                        return;
                    }
                    last = row.group;
                    const heading = $("<tr class=\"admidio-group-heading fw-bold\"></tr>");
                    const action = row.groupAction ? " <span class=\"ms-2 fw-normal\">" + row.groupAction + "</span>" : "";
                    if (requirementAt > 0 && requirementAt === creditsAt - 1 && row.groupRequirement) {
                        // The requirements of the group in their column, their parts beneath them.
                        heading.append($("<td></td>").attr("colspan", requirementAt).html(row.group + action));
                        heading.append($("<td></td>").html(row.groupRequirement));
                        heading.append($("<td></td>").addClass(creditsClass).html(row.groupCredits));
                        if (shown.length - creditsAt - 1 > 0) {
                            heading.append($("<td></td>").attr("colspan", shown.length - creditsAt - 1));
                        }
                    } else if (creditsAt > 0) {
                        heading.append($("<td></td>").attr("colspan", creditsAt).html(row.group + action));
                        heading.append($("<td></td>").addClass(creditsClass).html(row.groupTotal));
                        if (shown.length - creditsAt - 1 > 0) {
                            heading.append($("<td></td>").attr("colspan", shown.length - creditsAt - 1));
                        }
                    } else {
                        heading.append($("<td></td>").attr("colspan", shown.length).html(row.group + action
                            + (row.groupTotal === "" ? "" : "<span class=\"float-end\">" + row.groupTotal + "</span>")));
                    }
                    $(rows).eq(i).before(heading);
                });
            }
            function admReqApplyColumns() {
                admReqConfig.columns.forEach(function (c) {
                    admReqTable.column(c.key + ":name").visible(admReqShown(c.key), false);
                });
                admReqTable.columns.adjust();
                $("#adm_req_activities_table").toggleClass("adm-req-grouped", $("#adm_req_group").val() !== "");
                $(".adm-req-col-toggle").each(function () {
                    $(this).prop("disabled", admReqGroupColumns[$("#adm_req_group").val()] === $(this).data("column"));
                });
                admReqGroupHeadings(admReqTable);
            }

            const admReqTable = $("#adm_req_activities_table").DataTable({
                serverSide: true,
                processing: true,
                searching: false,
                responsive: true,
                fixedHeader: true,
                autoWidth: false,
                language: { url: admReqConfig.languageUrl, emptyTable: admReqConfig.emptyTable },
                pageLength: 25,
                layout: { topStart: "pageLength", topEnd: null, bottomStart: "info", bottomEnd: "paging" },
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, admReqConfig.allLabel]],
                order: [[1, "desc"]],
                ajax: {
                    url: admReqConfig.dataUrl,
                    data: function (d) {
                        d.requirement = $("#adm_req_requirement").val();
                        d.provider = $("#adm_req_provider").val();
                        d.credited_from = $("#adm_req_period_from").val();
                        d.credited_to = $("#adm_req_period_to").val();
                        d.query = $("#adm_req_query").val();
                        d.group = $("#adm_req_group").val();
                        d.granularity = $("#adm_req_granularity").val();
                        d.user = $("#adm_req_member").length ? $("#adm_req_member").val() : admReqConfig.user;
                    }
                },
                columns: admReqConfig.columns.map(function (c) {
                    return { data: c.key, name: c.key, orderable: c.sortable, visible: admReqShown(c.key) };
                }).concat([{ data: "actions", orderable: false, className: "text-end text-nowrap" }]),
                // The DOM of the table exists only once the language file has loaded, so the page length
                // control is moved into the toolbar row (as its first item) from here.
                initComplete: function () {
                    $("#adm_req_toolbar").prepend($(this.api().table().container()).find(".dt-length").detach());
                },
                drawCallback: function () {
                    admReqGroupHeadings(this.api());
                }
            });
            // The group headings are laid out over the columns that are showing, so they are
            // rebuilt whenever that changes - by the column menu or by the responsive layout.
            admReqTable.on("responsive-resize", function () {
                admReqGroupHeadings(admReqTable);
            });
            admReqApplyColumns();
            // The rows arrive after the page has set up its tooltips.
            $("#adm_req_activities_table").on("draw.dt", function () {
                this.querySelectorAll("[data-bs-toggle=\"tooltip\"]").forEach(function (el) {
                    bootstrap.Tooltip.getOrCreateInstance(el);
                });
            });

            let admReqQueryTimer = null;
            $("#adm_req_query").on("input", function () {
                clearTimeout(admReqQueryTimer);
                admReqQueryTimer = setTimeout(function () { admReqTable.ajax.reload(); }, 300);
            });
            // The overview above the list is that of the chosen member, so choosing another one loads
            // the page for them rather than only the table.
            $("#adm_req_member").on("change", function () {
                const member = $(this).val();
                window.location.href = admReqConfig.baseUrl + (member === "" ? "" : "&user=" + encodeURIComponent(member));
            });
            $("#adm_req_provider, #adm_req_period_from, #adm_req_period_to").on("change", function () {
                admReqTable.ajax.reload();
            });
            $("#adm_req_requirement").on("change", function () {
                admReqTable.ajax.reload();
            });
            $("#adm_req_group, #adm_req_granularity").on("change", function () {
                admReqState.group = $("#adm_req_group").val();
                admReqState.granularity = $("#adm_req_granularity").val();
                admReqSaveState();
                admReqToggleGranularity();
                admReqApplyColumns();
                admReqTable.ajax.reload();
            });
            $("#adm_req_view_reset").on("click", function () {
                try {
                    window.localStorage.removeItem(admReqStoreKey);
                } catch (e) {
                    // Nothing was stored, then.
                }
                window.location.reload();
            });
            $(".adm-req-col-toggle").on("change", function () {
                const key = $(this).data("column");
                admReqHidden = admReqHidden.filter(function (k) { return k !== key; });
                if (!$(this).is(":checked")) {
                    admReqHidden.push(key);
                }
                admReqState.hidden = admReqHidden;
                admReqSaveState();
                admReqApplyColumns();
            });
            $("#adm_req_filter").on("submit", function (e) { e.preventDefault(); });
            // Certificates dropped on the files cell of an activity are attached to it. The cell is
            // redrawn with the table, so the handlers sit on the table and not on the cells.
            function admReqUpload(zone, fileList) {
                const data = new FormData();
                data.append("adm_csrf_token", admReqConfig.csrfToken);
                Array.prototype.forEach.call(fileList, function (f) { data.append("userfile[]", f); });
                zone.addClass("adm-req-dropzone-busy");
                $.ajax({
                    url: admReqConfig.uploadUrl + "&uuid=" + encodeURIComponent(zone.data("uuid")),
                    type: "POST", data: data, processData: false, contentType: false, dataType: "json"
                }).done(function (result) {
                    $("#adm_req_drop_message").toggleClass("d-none", result.status === "success").html(result.message || "");
                }).fail(function () {
                    $("#adm_req_drop_message").removeClass("d-none").text(admReqConfig.uploadFailed);
                }).always(function () {
                    admReqTable.ajax.reload(null, false);
                });
            }
            $("#adm_req_activities_table").on("dragover dragenter", ".adm-req-dropzone", function (e) {
                e.preventDefault();
                $(this).addClass("adm-req-dropzone-over");
            }).on("dragleave dragend", ".adm-req-dropzone", function () {
                $(this).removeClass("adm-req-dropzone-over");
            }).on("drop", ".adm-req-dropzone", function (e) {
                e.preventDefault();
                $(this).removeClass("adm-req-dropzone-over");
                const files = e.originalEvent.dataTransfer.files;
                if (files.length > 0) { admReqUpload($(this), files); }
            });
            // A file dropped beside the target would make the browser open it and leave the page.
            $(document).on("dragover drop", function (e) {
                if (!$(e.target).closest(".adm-req-dropzone").length) { e.preventDefault(); }
            });
            // Empties every field of the filter bar; the member choice goes back to the own
            // activities.
            $("#adm_req_clear_filters").on("click", function () {
                if ($("#adm_req_member").length && $("#adm_req_member").val() !== "") {
                    window.location.href = admReqConfig.baseUrl;
                    return;
                }
                $("#adm_req_requirement, #adm_req_provider, #adm_req_period_from, #adm_req_period_to, #adm_req_query").val("");
                admReqTable.ajax.reload();
            });
            // The export takes the filters the table is showing, so the file is the list on screen.
            $(".adm-req-export").on("click", function () {
                const params = admReqTable.ajax.params();
                const keep = ["requirement", "provider", "credited_from", "credited_to", "query", "user"];
                const query = keep.reduce(function (p, k) {
                    p[k] = params[k];
                    return p;
                }, {});
                if ($(this).data("certificates")) {
                    query.certificates = 1;
                }
                if ($(this).data("format")) {
                    query.format = $(this).data("format");
                }
                window.location.href = admReqConfig.exportUrl + "&" + $.param(query);
            });
        ', true);

        $this->addHtmlByTemplate('requirements.activities.list.tpl');
    }

    /**
     * One page of the activity table as DataTables asks for it (server-side processing).
     *
     * @param array{requirement:string,period:string,user:string,query:string,provider:string,
     *     from:string,to:string,group:string,granularity:string} $filters the filter bar and the
     *     narrowing the page was opened with
     * @param array<int,array{0:string,1:string}> $order column key and direction, as the table asked
     * @return array<string,mixed> the DataTables response without `draw`
     * @throws Exception
     */
    public function listData(array $filters, array $order, int $start, int $length): array
    {
        global $gDb, $gL10n, $gSettingsManager;

        $filter = $this->resolveListFilter(
            $filters['requirement'],
            $filters['period'],
            $filters['user'],
            $filters['periodTo'] ?? '',
            (bool) ($filters['allMembers'] ?? false)
        );
        $groupBy = $filters['group'];
        // A total of the credits of several members says nothing about any of them, and the period
        // a heading offers to submit for review is the user's own, so the group headings of a list of
        // all members carry their label only.
        $singleMember = $filter['userId'] !== null;
        $notSet = SecurityUtils::encodeHTML($gL10n->get('PLG_REQUIREMENTS_NOT_SPECIFIED'));
        $service = new ActivityService($gDb);
        $groupTotals = array();
        if ($groupBy === '') {
            $result = $service->findActivityRows($this->serviceFilter($filters, $filter), '', $order, $start, $length);
        } else {
            // A group may run on over several pages, and its heading shows the total of all of it -
            // so a grouped list reads every row it filters, totals the groups, and only then cuts
            // out the page. The groups are runs of consecutive rows, so the cut keeps them whole.
            $result = $service->findActivityRows($this->serviceFilter($filters, $filter), $groupBy, $order);
            // The parts ride on the rows of their parents, so their totals are those of the parts
            // of every row of the group - the "thereof" is what decides a part of the requirement.
            $allParts = $service->findPartCredits(array_column($result['rows'], 'rqa_id'));
            foreach ($result['rows'] as $row) {
                if ($row['rac_id'] === null || !$singleMember) {
                    continue;
                }
                $label = $this->groupLabel($row, $groupBy, $filters['granularity'], $filter['type'] === null, $notSet);
                $requirement = self::requirementName($row);
                $groupTotals[$label][$requirement] = self::addToTotal($groupTotals[$label][$requirement] ?? array(), $row);
                $groupTotals[$label][$requirement]['name'] = (string) $row['rqt_name'];
                foreach ($allParts[$row['rqa_id'] . '|' . $row['rqt_id'] . '|' . $row['rac_period_reference']] ?? array() as $part) {
                    $partName = self::requirementName($part);
                    $groupTotals[$label][$requirement]['parts'][$partName] =
                        self::addToTotal($groupTotals[$label][$requirement]['parts'][$partName] ?? array(), $part);
                    $groupTotals[$label][$requirement]['parts'][$partName]['name'] = (string) $part['rqt_name'];
                }
            }
            $result['rows'] = array_slice($result['rows'], max(0, $start), $length > 0 ? $length : null);
        }

        $dateFormat = $gSettingsManager->getString('system_date');
        $formatDate = static fn(?string $ymd): string => $ymd === null || $ymd === ''
            ? '' : \DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10))->format($dateFormat);
        // The parts of the parents on this page, for the second line of their row.
        $partsByParent = $service->findPartCredits(array_column($result['rows'], 'rqa_id'));
        $filesByActivity = ActivityFileService::isEnabled()
            ? (new ActivityFileService($gDb))->listForActivities(array_column($result['rows'], 'rqa_id'))
            : array();

        $data = array();
        foreach ($result['rows'] as $row) {
            $editUrl = $this->pageUrl('index.php', array('mode' => 'edit', 'uuid' => $row['rqa_uuid']));
            $rowId = 'adm_requirements_activity_' . $row['rqa_uuid'] . '_' . (int) $row['rac_id'];

            $entity = new Activity($gDb);
            $entity->setArray($row);
            $editable = $entity->isEditable();

            $periodText = self::periodText($row);
            $requirement = self::requirementName($row);
            $provider = self::providerName($row);

            $date = $formatDate($row['rqa_begin_date']);
            if ($row['rqa_end_date'] !== null && $row['rqa_end_date'] !== $row['rqa_begin_date']) {
                $date .= ' – ' . $formatDate($row['rqa_end_date']);
            }

            // Each part is a second line in the requirement and credits cells, in the order of the requirements.
            $requirementCell = $requirement === '' ? '' : self::requirementLabel($requirement, (string) $row['rqt_name']);
            $creditsCell = $row['rac_id'] === null ? '' : self::creditsCell($row['rac_credits_claimed'], $row['rac_credits_accepted']);
            if ($row['rac_id'] !== null) {
                $partKey = $row['rqa_id'] . '|' . $row['rqt_id'] . '|' . $row['rac_period_reference'];
                foreach ($partsByParent[$partKey] ?? array() as $part) {
                    [$partRequirement, $partCredits] = self::partLines(
                        self::requirementName($part),
                        (string) $part['rqt_name'],
                        self::creditsCell($part['rac_credits_claimed'], $part['rac_credits_accepted'])
                    );
                    $requirementCell .= $partRequirement;
                    $creditsCell .= $partCredits;
                }
            }

            $group = '';
            $groupTotal = '';
            $groupRequirement = '';
            $groupCredits = '';
            if ($groupBy !== '') {
                $group = $this->groupLabel($row, $groupBy, $filters['granularity'], $filter['type'] === null, $notSet);
                $groupTotal = self::groupTotal($groupTotals[$group] ?? array());
                // The heading names the requirements of its group in that column and lays out their
                // parts as the rows below it do, their totals beside them in the Credits column.
                if (($groupTotals[$group] ?? array()) !== array()) {
                    [$groupRequirement, $groupCredits] = self::groupCells($groupTotals[$group]);
                }
            }

            // The confirmation is shown as HTML, the text around the title is markup of its own,
            // and the title is what the member typed.
            $title = SecurityUtils::encodeHTML((string) $row['rqa_title']);
            $actions = array();
            $actions[] = array('id' => 'edit', 'url' => $editUrl, 'icon' => 'bi bi-pencil-square', 'tooltip' => $gL10n->get('SYS_EDIT'));
            // The review of the activity, for its member: submit it, ask for a new decision, or
            // answer a question of the reviewer.
            if ((int) $row['rqa_user_id'] === self::currentUserId()) {
                $reviewActions = $this->reviewActionsCache[(int) $row['rqa_id']]
                    ??= (new ReviewService($gDb))->activityActions((int) $row['rqa_id']);
                foreach (array(
                    'submit' => array('submit-activity', 'bi bi-clipboard-check', 'PLG_REQUIREMENTS_REVIEW_SUBMIT_ACTIVITY'),
                    'resubmit' => array('resubmit', 'bi bi-reply', 'PLG_REQUIREMENTS_REVIEW_RESUBMIT'),
                    'reReview' => array('rereview', 'bi bi-arrow-repeat', 'PLG_REQUIREMENTS_REVIEW_REREVIEW')
                ) as $flag => [$action, $icon, $label]) {
                    if ($reviewActions[$flag]) {
                        $actions[] = array('id' => 'review-' . $action, 'icon' => $icon, 'tooltip' => $gL10n->get($label),
                            'url' => $this->pageUrl('index.php', array('mode' => 'review', 'action' => $action, 'uuid' => $row['rqa_uuid'])));
                    }
                }
            }
            // A draft only exists under the until_submitted policy, where submitting is what hands
            // the activity over for review - and the only way out of draft for its owner.
            if ($editable && (string) $row['rqa_status'] === 'draft') {
                $actions[] = $this->confirmedPostAction(
                    $rowId,
                    $this->pageUrl('index.php', array('mode' => 'submit', 'uuid' => $row['rqa_uuid'])),
                    $gL10n->get('PLG_REQUIREMENTS_SUBMIT_CONFIRM', array($title)),
                    'bi bi-send',
                    $gL10n->get('PLG_REQUIREMENTS_SUBMIT'),
                    'admReqReloadPage',
                    'submit'
                );
            }
            if ($editable) {
                $actions[] = $this->confirmedPostAction(
                    $rowId,
                    $this->pageUrl('index.php', array('mode' => 'delete', 'uuid' => $row['rqa_uuid'])),
                    $gL10n->get('SYS_WANT_DELETE_ENTRY', array($title)),
                    'bi bi-trash',
                    $gL10n->get('SYS_DELETE'),
                    'admReqReloadPage',
                    'delete'
                );
            }

            $data[] = array(
                'DT_RowId' => $rowId,
                'group' => $group,
                'groupTotal' => $groupTotal,
                'groupRequirement' => $groupRequirement,
                'groupCredits' => $groupCredits,
                'groupAction' => $groupBy === 'period' && $singleMember ? $this->periodReviewAction($row) : '',
                'period' => SecurityUtils::encodeHTML($periodText),
                'date' => SecurityUtils::encodeHTML($date),
                'title' => '<a href="' . $editUrl . '">' . SecurityUtils::encodeHTML((string) $row['rqa_title']) . '</a>',
                'requirement' => $requirementCell,
                'credits' => $creditsCell,
                'provider' => SecurityUtils::encodeHTML($provider),
                'member' => '<a href="' . $this->pageUrl('index.php', array('mode' => 'list', 'user' => $row['user_uuid'])) . '">'
                    . SecurityUtils::encodeHTML(trim($row['last_name'] . ', ' . $row['first_name'], ', ')) . '</a>',
                'attendance' => (float) $row['rqa_attendance'] > 0 ? self::formatCredits($row['rqa_attendance']) : '',
                'certificate' => SecurityUtils::encodeHTML($formatDate($row['rqa_certificate_date'])),
                'files' => $this->filesCell(
                    $filesByActivity[(int) $row['rqa_id']] ?? array(),
                    $editable || ((int) $row['rqa_user_id'] === self::currentUserId() && $entity->mayAddFiles())
                        ? (string) $row['rqa_uuid'] : ''
                ),
                'actions' => $this->statusIcon($row) . self::actionsHtml(ListActions::filter('requirements-activities', $actions, $row))
            );
        }

        return array(
            'recordsTotal' => $result['count'],
            'recordsFiltered' => $result['count'],
            'data' => $data
        );
    }

    /**
     * The filter bar and the narrowing the page was opened with, as findActivityRows() takes them.
     *
     * @param array<string,string> $filters
     * @param array<string,mixed> $resolved what resolveListFilter() made of the narrowing
     * @return array<string,mixed>
     * @throws Exception
     */
    private function serviceFilter(array $filters, array $resolved): array
    {
        global $gDb;

        $providerId = null;
        if ($filters['provider'] !== '') {
            foreach ((new ProviderService($gDb))->findVisible() as $provider) {
                if ($provider['rqp_uuid'] === $filters['provider']) {
                    $providerId = (int) $provider['rqp_id'];
                    break;
                }
            }
            // An unknown provider finds nothing, rather than quietly dropping the filter.
            $providerId ??= 0;
        }

        return array(
            'userId' => $resolved['userId'],
            'query' => $filters['query'],
            'requirementTypeId' => $resolved['type'] === null ? null : (int) $resolved['type']['rqt_id'],
            'periodRange' => $resolved['periodRange'],
            'providerId' => $providerId,
            'creditedFrom' => $filters['creditedFrom'],
            'creditedTo' => $filters['creditedTo']
        );
    }

    /**
     * Send the activities the list shows for these filters as an Excel file in the importer's
     * layout, or - with $withCertificates - as a ZIP of that file and the certificates, which the
     * import wizard takes back as it is. See ActivityExportService.
     *
     * @param array<string,string> $filters as for listData()
     * @throws Exception|\PhpOffice\PhpSpreadsheet\Writer\Exception
     */
    public function export(array $filters, bool $withCertificates = false, string $format = 'xlsx'): void
    {
        global $gDb, $gL10n;

        $resolved = $this->resolveListFilter(
            $filters['requirement'],
            $filters['period'],
            $filters['user'],
            $filters['periodTo'] ?? '',
            (bool) ($filters['allMembers'] ?? false)
        );
        $filter = $this->serviceFilter($filters, $resolved);
        $service = new ActivityExportService($gDb);
        $filename = 'requirements-activities-' . date('Y-m-d');

        if ($format === 'pdf') {
            $pdf = $service->pdf($filter, $gL10n->get('PLG_REQUIREMENTS_ACTIVITIES'));
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $filename . '.pdf"');
            header('Content-Length: ' . strlen($pdf));
            header('Cache-Control: private, must-revalidate');
            echo $pdf;
            return;
        }

        if (!$withCertificates) {
            $spreadsheet = $service->spreadsheet($filter);
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '.xlsx"');
            header('Cache-Control: private, must-revalidate');
            (new Xlsx($spreadsheet))->save('php://output');
            return;
        }

        if (!ActivityFileService::isEnabled()) {
            throw new Exception('PLG_REQUIREMENTS_FILES_DISABLED');
        }
        $zipPath = tempnam(sys_get_temp_dir(), 'reqexport');
        try {
            $service->archive($filter, $zipPath);
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $filename . '.zip"');
            header('Content-Length: ' . filesize($zipPath));
            header('Cache-Control: private, must-revalidate');
            readfile($zipPath);
        } finally {
            @unlink($zipPath);
        }
    }

    /**
     * The certificates of an activity as one paperclip per file, each a download link named by its
     * tooltip, so the column stays narrow however long the file names are.
     *
     * @param array<int,array<string,mixed>> $files
     */
    private function filesCell(array $files, string $dropUuid = ''): string
    {
        $html = '';
        foreach ($files as $file) {
            $html .= '<a class="admidio-icon-link" href="' . $this->pageUrl('file.php', array('uuid' => $file['raf_uuid']))
                . '"><i class="bi bi-paperclip" data-bs-toggle="tooltip" title="'
                . SecurityUtils::encodeHTML((string) $file['raf_name']) . '"></i></a>';
        }
        // The cell of an activity the viewer may edit takes certificates dropped on it. The wrapper
        // keeps a minimum size, so that an empty cell is a target as well.
        return $dropUuid === '' ? $html : '<div class="adm-req-dropzone" data-uuid="'
            . SecurityUtils::encodeHTML($dropUuid) . '">' . $html . '</div>';
    }

    /**
     * Claimed and accepted credits in one cell. Where a reviewer accepted a different amount, the
     * claim is struck through and the accepted amount stands beside it; otherwise one number says
     * it all, and an unreviewed claim is simply the claim.
     */
    private static function creditsCell(mixed $claimed, mixed $accepted): string
    {
        $claimedText = self::formatCredits($claimed);
        $acceptedText = self::formatCredits($accepted);
        if ($acceptedText === '' || $acceptedText === $claimedText) {
            return $claimedText;
        }
        return '<del class="text-body-secondary">' . $claimedText . '</del> ' . $acceptedText;
    }

    /**
     * The heading of the group a row belongs to, as HTML. A period only names one together with its
     * requirement once the list shows several requirements.
     */
    private function groupLabel(array $row, string $groupBy, string $granularity, bool $allRequirements, string $notSet): string
    {
        $label = match ($groupBy) {
            'period' => self::periodText($row) === '' ? '' : self::periodText($row)
                . ($allRequirements ? ' · ' . self::requirementName($row) : ''),
            'requirement' => self::requirementName($row),
            'provider' => self::providerName($row),
            'begin' => self::dateGroupLabel($row['rqa_begin_date'], $granularity),
            'end' => self::dateGroupLabel($row['rqa_end_date'] ?? $row['rqa_begin_date'], $granularity),
            'certificate' => self::dateGroupLabel($row['rqa_certificate_date'], $granularity),
            default => ''
        };
        return $label === '' ? $notSet : SecurityUtils::encodeHTML($label);
    }

    /**
     * The credits of a whole group, shown in the Credits column of its heading and in the same form
     * as that column. A group of several requirements is totalled per requirement, because hours of
     * one requirement and points of another add up to nothing anybody could read.
     *
     * The parts of a requirement follow it on lines of their own, as "thereof" - for a period group
     * they are as much the answer to "was it reached" as the total of the parent.
     *
     * @param array<string,array{claimed:float,credited:float,parts?:array<string,array{claimed:float,credited:float}>}> $totals by requirement
     */
    private static function groupTotal(array $totals): string
    {
        global $gL10n;

        if ($totals === array()) {
            return '';
        }

        $blocks = array();
        $withParts = false;
        foreach ($totals as $requirement => $total) {
            $cell = self::creditsCell($total['claimed'], $total['credited']);
            $block = count($totals) > 1 ? SecurityUtils::encodeHTML($requirement) . ': ' . $cell : $cell;
            foreach ($total['parts'] ?? array() as $partName => $part) {
                $withParts = true;
                $block .= '<div class="small fw-normal text-body-secondary"><i class="bi bi-arrow-return-right"></i> '
                    . SecurityUtils::encodeHTML($gL10n->get('PLG_REQUIREMENTS_THEREOF_PART', array($partName))) . ': '
                    . self::creditsCell($part['claimed'], $part['credited']) . '</div>';
            }
            $blocks[] = $block;
        }
        // With parts, each requirement needs lines of its own; without, one line reads best.
        return $withParts ? '<div>' . implode('</div><div>', $blocks) . '</div>' : implode(' &middot; ', $blocks);
    }

    /**
     * The requirement and credits cells of the heading of a group: each requirement of the group
     * and its total, then each of its parts with its total, on lines of their own, as in the rows
     * of its activities. The lines of both cells match, so a total stands beside its requirement.
     *
     * @param array<string,array{name:string,claimed:float,credited:float,parts?:array<string,array{name:string,claimed:float,credited:float}>}> $totals
     * @return array{0:string,1:string}
     */
    private static function groupCells(array $totals): array
    {
        $requirementCell = '';
        $creditsCell = '';
        foreach ($totals as $requirement => $total) {
            $requirementCell .= '<div>' . self::requirementLabel((string) $requirement, $total['name']) . '</div>';
            $creditsCell .= '<div>' . self::creditsCell($total['claimed'], $total['credited']) . '</div>';
            foreach ($total['parts'] ?? array() as $partName => $part) {
                [$partRequirement, $partCredits] = self::partLines(
                    (string) $partName,
                    $part['name'],
                    self::creditsCell($part['claimed'], $part['credited']),
                    ' fw-normal'
                );
                $requirementCell .= $partRequirement;
                $creditsCell .= $partCredits;
            }
        }
        return array($requirementCell, $creditsCell);
    }

    /** A requirement by its short name, with its full name as the tooltip. */
    private static function requirementLabel(string $shortName, string $name): string
    {
        return '<span title="' . SecurityUtils::encodeHTML($name) . '">' . SecurityUtils::encodeHTML($shortName) . '</span>';
    }

    /**
     * The lines a part of a requirement adds to the requirement cell and to the credits cell.
     *
     * @param string $credits the credits as HTML, from creditsCell()
     * @return array{0:string,1:string}
     */
    private static function partLines(string $shortName, string $name, string $credits, string $class = ''): array
    {
        return array(
            '<div class="small text-body-secondary ps-3' . $class . '"><i class="bi bi-arrow-return-right"></i> '
                . self::requirementLabel($shortName, $name) . '</div>',
            '<div class="small text-body-secondary' . $class . '">' . $credits . '</div>'
        );
    }

    /**
     * Add one credit row to a running total of claimed and credited (accepted, else claimed) credits.
     *
     * @param array{claimed?:float,credited?:float} $total
     * @param array<string,mixed> $credit with rac_credits_claimed and rac_credits_accepted
     * @return array{claimed:float,credited:float}
     */
    private static function addToTotal(array $total, array $credit): array
    {
        $total['claimed'] = ($total['claimed'] ?? 0.0) + (float) $credit['rac_credits_claimed'];
        $total['credited'] = ($total['credited'] ?? 0.0)
            + (float) ($credit['rac_credits_accepted'] ?? $credit['rac_credits_claimed']);
        return $total;
    }

    /**
     * The credited period of a row as its control shows it: "2026", "2026 Q2", "2026-03", ...
     */
    private static function periodText(array $row): string
    {
        if ($row['rac_period_reference'] === null) {
            return '';
        }
        $kind = FulfilmentService::periodControlKindFor((string) $row['rqt_period_anchor'], (string) $row['rqt_period_unit']);
        $parts = FulfilmentService::periodControlValue($kind, (string) $row['rac_period_reference']);
        return $parts['quarter'] !== '' ? $parts['value'] . ' Q' . $parts['quarter'] : $parts['value'];
    }

    /** The requirement of a row by its short name, or its name where it has none. */
    private static function requirementName(array $row): string
    {
        $name = (string) ($row['rqt_short_name'] ?? '');
        return $name !== '' ? $name : (string) ($row['rqt_name'] ?? '');
    }

    /** The provider of a row by its short name, or its name where it has none. */
    private static function providerName(array $row): string
    {
        $name = (string) ($row['rqa_provider_short_name'] ?? '');
        return $name !== '' ? $name : (string) ($row['rqa_provider_name'] ?? '');
    }

    /**
     * The year, quarter or month a date falls in, as the heading of a date group.
     */
    private static function dateGroupLabel(?string $ymd, string $granularity): string
    {
        if ($ymd === null || $ymd === '') {
            return '';
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));
        return match ($granularity) {
            'quarter' => $date->format('Y') . ' Q' . (intdiv((int) $date->format('n') - 1, 3) + 1),
            'month' => $date->format('Y-m'),
            default => $date->format('Y')
        };
    }

    /**
     * The row actions as icon links, the markup sys-template-parts/list.functions.tpl gives a row
     * on a wide screen. The table rows are built here rather than by Smarty, because they arrive
     * as JSON.
     */
    private static function actionsHtml(array $actions): string
    {
        $html = '';
        foreach ($actions as $action) {
            $icon = '<i class="' . $action['icon'] . '" data-bs-toggle="tooltip" title="'
                . SecurityUtils::encodeHTML($action['tooltip']) . '"></i>';
            // The list_row_actions filter may add actions of any kind, so the id is passed on and an
            // action without a target is a plain icon.
            $id = empty($action['id']) ? '' : ' data-action-id="' . SecurityUtils::encodeHTML($action['id']) . '"';
            if (isset($action['dataHref']) && isset($action['dataMessage'])) {
                $html .= '<a class="admidio-icon-link admidio-messagebox" href="javascript:void(0);" data-buttons="yes-no"' . $id
                    . ' data-message="' . SecurityUtils::encodeHTML($action['dataMessage']) . '"'
                    . ' data-href="' . SecurityUtils::encodeHTML($action['dataHref']) . '">' . $icon . '</a>';
            } else {
                $html .= '<a class="admidio-icon-link" href="' . ($action['url'] ?? 'javascript:void(0);') . '"' . $id . '>' . $icon . '</a>';
            }
        }
        return $html;
    }

    /**
     * The activity status for the actions column: draft is amber and withdrawn is red. Submitted is
     * the normal state and gets no icon of its own - a green check would read as "approved" - so it
     * shows one only where a review verdict exists, which is then the tooltip.
     */
    private function statusIcon(array $activity): string
    {
        global $gL10n;

        $status = (string) ($activity['rqa_status'] ?? '');
        // A row of the list is one credit, and the decision is that credit's.
        $verdict = (string) ($activity['rac_review_status'] ?? '');
        if ($verdict === ReviewService::CREDIT_OPEN && $status !== 'draft' && $status !== 'withdrawn') {
            return '<i class="bi bi-hourglass-split text-primary" data-bs-toggle="tooltip" title="'
                . SecurityUtils::encodeHTML($gL10n->get('PLG_REQUIREMENTS_REVIEW_OPEN')) . '"></i> ';
        }

        if ($status === 'draft') {
            [$icon, $colour, $text] = array('bi-pencil-fill', 'text-warning', $gL10n->get('PLG_REQUIREMENTS_STATUS_DRAFT'));
        } elseif ($status === 'withdrawn') {
            [$icon, $colour, $text] = array('bi-x-circle-fill', 'text-danger', $gL10n->get('PLG_REQUIREMENTS_STATUS_WITHDRAWN'));
        } else {
            // Submitted and still open: nothing to flag. Only a decision of the review is worth an icon.
            [$icon, $colour, $key] = match ($verdict) {
                'accepted' => array('bi-check-circle-fill', 'text-success', 'PLG_REQUIREMENTS_REVIEW_ACCEPTED'),
                'partially_accepted' => array('bi-dash-circle-fill', 'text-warning', 'PLG_REQUIREMENTS_REVIEW_PARTIALLY_ACCEPTED'),
                'not_accepted' => array('bi-x-circle-fill', 'text-danger', 'PLG_REQUIREMENTS_REVIEW_NOT_ACCEPTED'),
                'clarification' => array('bi-question-circle-fill', 'text-warning', 'PLG_REQUIREMENTS_REVIEW_CLARIFICATION'),
                default => array('', '', '')
            };
            if ($icon === '') {
                return '';
            }
            $text = $gL10n->get($key);
        }

        return '<i class="bi ' . $icon . ' ' . $colour . '" data-bs-toggle="tooltip" title="'
            . SecurityUtils::encodeHTML($text) . '"></i> ';
    }

    /**
     * @throws Exception|\Smarty\Exception
     */
    public function createEditForm(string $activityUUID): void
    {
        global $gDb, $gL10n, $gCurrentSession, $gCurrentUser;

        $activity = new Activity($gDb);
        $existingCredits = array();
        // Seeing an activity and being allowed to change it are two questions. Under the
        // until_submitted policy a member's own submitted activity is visible but not editable, and
        // refusing the page outright would leave the list linking somewhere they cannot go - so the
        // page opens read-only instead.
        $readOnly = false;
        if ($activityUUID !== '') {
            $activity->readDataByUuid($activityUUID);
            // A reviewer sees what a review covers of somebody's activity in the pop-up of the review
            // page; the form, with every credit of the activity, is its member's and the administrators'.
            if ((int) $activity->getValue('rqa_id') === 0 || !$activity->isOwnedOrAdministered()) {
                throw new Exception('SYS_NO_RIGHTS');
            }
            $readOnly = !$activity->isEditable();
            $existingCredits = (new ActivityService($gDb))->creditsForActivity((int) $activity->getValue('rqa_id'));
            $this->setHeadline($readOnly
                ? $gL10n->get('PLG_REQUIREMENTS_ACTIVITY_VIEW')
                : $gL10n->get('SYS_EDIT_VAR', array($gL10n->get('PLG_REQUIREMENTS_ACTIVITY'))));
        } else {
            $this->setHeadline($gL10n->get('SYS_CREATE_VAR', array($gL10n->get('PLG_REQUIREMENTS_ACTIVITY'))));
        }
        $this->setHtmlID('adm_requirements_activity_edit');

        if (!$readOnly) {
            $returnUrl = $this->pageUrl('index.php', array('mode' => 'edit', 'uuid' => $activityUUID));
            $this->addPageFunctionsMenuItem(
                'menu_item_requirements_provider_add',
                $gL10n->get('PLG_REQUIREMENTS_PROVIDER_CREATE'),
                $this->pageUrl('providers.php', array('mode' => 'edit', 'return' => $returnUrl)),
                'bi-plus-circle-fill'
            );
        }

        $isAdmin = $this->isAdmin();
        // A read-only field still submits its value, which is what keeps the form payload
        // complete; a select cannot be made read-only in a browser, so it is disabled instead.
        $textProperty = $readOnly ? FormPresenter::FIELD_READONLY : FormPresenter::FIELD_DEFAULT;
        $requiredProperty = $readOnly ? FormPresenter::FIELD_READONLY : FormPresenter::FIELD_REQUIRED;
        $choiceProperty = $readOnly ? FormPresenter::FIELD_DISABLED : FormPresenter::FIELD_DEFAULT;
        $filesEnabled = ActivityFileService::isEnabled();
        $form = new FormPresenter(
            'adm_requirements_activity_edit_form',
            'requirements.activity.edit.tpl',
            $this->pageUrl('index.php', array('mode' => 'save', 'uuid' => $activityUUID)),
            $this,
            // Without this the form is urlencoded and $_FILES stays empty, so the upload field
            // would render and silently do nothing.
            array('enableFileUpload' => $filesEnabled && !$readOnly)
        );

        $form->addInput('rqa_title', $gL10n->get('SYS_TITLE'), (string) $activity->getValue('rqa_title'),
            array('maxLength' => 255, 'property' => $requiredProperty));

        $providers = array('' => '');
        foreach ((new ProviderService($gDb))->findVisible() as $provider) {
            $providers[(int) $provider['rqp_id']] = $provider['rqp_name']
                . ($provider['rqp_qualified'] ? ' ★' : '');
        }
        $providers['__new__'] = '＋ ' . $gL10n->get('PLG_REQUIREMENTS_PROVIDER_CREATE_NEW');
        $form->addSelectBox('rqa_provider_id', $gL10n->get('PLG_REQUIREMENTS_PROVIDER'), $providers,
            array('defaultValue' => (int) $activity->getValue('rqa_provider_id'),
                'showContextDependentFirstEntry' => false, 'property' => $choiceProperty,
                'helpTextId' => 'PLG_REQUIREMENTS_PROVIDER_CREATE_NEW_HELP'));

        $beginTime = (string) $activity->getValue('rqa_begin_time', 'database');
        $endTime = (string) $activity->getValue('rqa_end_time', 'database');
        $form->addCheckbox('rqa_full_day', $gL10n->get('PLG_REQUIREMENTS_FULL_DAY'),
            $beginTime === '' && $endTime === '',
            array('helpTextId' => 'PLG_REQUIREMENTS_FULL_DAY_DESC', 'property' => $choiceProperty));
        $form->addInput('rqa_begin', $gL10n->get('SYS_START'),
            self::dateTimeValue((string) $activity->getValue('rqa_begin_date', 'database'), $beginTime),
            array('type' => 'datetime', 'property' => $requiredProperty));
        $form->addInput('rqa_end', $gL10n->get('SYS_END'),
            self::dateTimeValue((string) $activity->getValue('rqa_end_date', 'database'), $endTime),
            array('type' => 'datetime', 'property' => $textProperty));

        // Toggle the two time inputs with the full-day checkbox; keep begin <= end.
        $this->addJavascript('
            function admReqToggleFullDay() {
                var t = $("#rqa_begin_time, #rqa_end_time");
                if ($("#rqa_full_day").is(":checked")) {
                    t.val("00:00").closest("div").hide();
                } else {
                    t.closest("div").show();
                }
            }
            admReqToggleFullDay();
            $("#rqa_full_day").on("change", admReqToggleFullDay);
            $("#rqa_begin").on("change", function () {
                if ($("#rqa_end").val() === "" || $("#rqa_end").val() < $("#rqa_begin").val()) {
                    $("#rqa_end").val($("#rqa_begin").val());
                }
            });
        ', true);
        $form->addInput('rqa_attendance', $gL10n->get('PLG_REQUIREMENTS_ATTENDANCE'),
            (string) $activity->getValue('rqa_attendance'),
            array('type' => 'number', 'minNumber' => 0, 'step' => 0.01, 'property' => $textProperty));
        $form->addInput('rqa_certificate_date', $gL10n->get('PLG_REQUIREMENTS_CERTIFICATE_DATE'),
            (string) $activity->getValue('rqa_certificate_date', 'database'),
            array('type' => 'date', 'property' => $textProperty,
                'helpTextId' => 'PLG_REQUIREMENTS_CERTIFICATE_DATE_HELP'));
        $form->addInput('rqa_url', $gL10n->get('SYS_WEBSITE'), (string) $activity->getValue('rqa_url'),
            array('maxLength' => 2000, 'type' => 'url', 'property' => $textProperty));
        $form->addMultilineTextInput('rqa_location', $gL10n->get('PLG_REQUIREMENTS_LOCATION'),
            (string) $activity->getValue('rqa_location'), 2, array('property' => $textProperty));
        $form->addMultilineTextInput('rqa_description', $gL10n->get('SYS_DESCRIPTION'),
            (string) $activity->getValue('rqa_description'), 4, array('property' => $textProperty));
        $form->addMultilineTextInput('rqa_comments', $gL10n->get('SYS_COMMENT'),
            (string) $activity->getValue('rqa_comments'), 3, array('property' => $textProperty));

        // Credit inputs, one compact row per creditable requirement type. Rows for requirements that
        // currently apply to the member (or that already carry a credit) are shown; the rest are
        // hidden and offered through the "add another requirement" selector. Every field stays a
        // registered form element so validate() accepts the payload; the template does the layout.
        $targetUserId = $activityUUID !== ''
            ? (int) $activity->getValue('rqa_user_id')
            : (int) $gCurrentUser->getValue('usr_id');
        $applicable = array_flip((new FulfilmentService($gDb))->applicableRequirementTypeIds($targetUserId));

        $defaultPeriodDate = (string) $activity->getValue('rqa_begin_date', 'database');
        $maxYear = (string) ((int) date('Y') + 1);

        $creditFields = array();
        foreach ($this->creditableTypes($existingCredits, $targetUserId) as $type) {
            $typeId = (int) $type['rqt_id'];
            $current = $existingCredits[$typeId] ?? null;
            $shown = $current !== null || isset($applicable[$typeId]);

            $typeEntity = new RequirementType($gDb);
            $typeEntity->setArray($type);
            $kind = FulfilmentService::periodControlKind($typeEntity);

            $claimedField = 'credit_' . $typeId;
            $periodField = 'period_' . $typeId;
            $quarterField = 'periodq_' . $typeId;

            $form->addInput($claimedField, $gL10n->get('PLG_REQUIREMENTS_CREDITS_CLAIMED'),
                (string) ($current['rac_credits_claimed'] ?? ''),
                array('type' => 'number', 'minNumber' => 0, 'step' => 0.01));
            // Registered so validate() accepts the payload; rendered by the template as a native
            // month/week picker, a year field or a date field depending on $kind.
            $form->addInput($periodField, $gL10n->get('PLG_REQUIREMENTS_CREDITED_PERIOD'),
                (string) ($current['rac_period_reference'] ?? ''));
            if ($kind === 'quarter') {
                $form->addSelectBox($quarterField, $gL10n->get('PLG_REQUIREMENTS_PERIOD_QUARTER'),
                    array('1' => 'Q1', '2' => 'Q2', '3' => 'Q3', '4' => 'Q4'),
                    array('showContextDependentFirstEntry' => false));
            }

            $ref = (string) ($current['rac_period_reference'] ?? $defaultPeriodDate);
            $parts = FulfilmentService::periodControlValue($kind, $ref);

            $creditFields[] = array(
                'typeId' => $typeId,
                'parentId' => (int) $type['rqt_parent_id'],
                'name' => SecurityUtils::encodeHTML((string) $type['rqt_name']),
                'shown' => $shown,
                'isNew' => $current === null,
                'kind' => $kind,
                'maxYear' => $maxYear,
                'periodId' => $periodField,
                'quarterId' => $quarterField,
                'periodValue' => SecurityUtils::encodeHTML($parts['value']),
                'quarterValue' => $parts['quarter'],
                'claimedId' => $claimedField,
                'claimedValue' => SecurityUtils::encodeHTML((string) ($current['rac_credits_claimed'] ?? '')),
                'acceptedValue' => $current === null || $current['rac_credits_accepted'] === null
                    ? '' : self::formatCredits($current['rac_credits_accepted']),
                'reviewStatus' => (string) ($current['rac_review_status'] ?? ''),
                'reviewStatusText' => (string) ($current['rac_review_status'] ?? '') === ''
                    ? '' : $gL10n->get(ReviewNotifier::creditStatusLabelKey((string) $current['rac_review_status'])),
                'reviewStatusClass' => ReviewPresenter::creditStatusClass((string) ($current['rac_review_status'] ?? '')),
                'reviewComment' => SecurityUtils::encodeHTML((string) ($current['rac_review_comment'] ?? '')),
                'reviewChanged' => (string) ($current['rac_review_changed'] ?? '') === '' ? ''
                    : $gL10n->get('PLG_REQUIREMENTS_REVIEW_CHANGED_SINCE', array(substr((string) $current['rac_review_changed'], 0, 10)))
            );
        }
        // A sub-requirement is entered as "thereof" under its parent: the rows follow their parent,
        // and a parent whose part is on show is on show as well, so that the part has something to be a part of.
        $shownParts = array();
        foreach ($creditFields as $field) {
            if ($field['parentId'] > 0 && $field['shown']) {
                $shownParts[$field['parentId']] = true;
            }
        }
        $ordered = array();
        foreach ($creditFields as $field) {
            if ($field['parentId'] > 0) {
                continue;
            }
            if (isset($shownParts[$field['typeId']]) && !$field['shown']) {
                $field['shown'] = true;
            }
            $ordered[] = $field;
            foreach ($creditFields as $part) {
                if ($part['parentId'] === $field['typeId']) {
                    $ordered[] = $part;
                }
            }
        }
        // A part whose parent is not creditable here (inactive, or foreign) is left out of the form.
        $creditFields = $ordered;
        // The selector offers the hidden rows in the same order, a part indented under its parent.
        $optionalCreditTypes = array();
        foreach ($creditFields as $field) {
            if (!$field['shown']) {
                $optionalCreditTypes[] = array(
                    'typeId' => $field['typeId'],
                    'name' => $field['name'],
                    'isPart' => $field['parentId'] > 0
                );
            }
        }
        $this->assignSmartyVariable('optionalCreditTypes', $optionalCreditTypes);

        // The credited period follows the dates of the activity until the member sets it: a period
        // that was empty when the form opened, or that only this script has filled, moves with the
        // date last entered. A date input reports every keystroke of its year as a change - "0002",
        // "0020", "0202" - so a year before 1900 is a date still being typed, not one to follow.
        // A requirement row added from the selector starts with that period and with the attendance
        // hours as its claim, which is what most activities count with.
        $this->addJavascript('
            function admReqIsoWeek(d) {
                var t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
                t.setUTCDate(t.getUTCDate() + 4 - (t.getUTCDay() || 7));
                var y = t.getUTCFullYear();
                var w = Math.ceil((((t - Date.UTC(y, 0, 1)) / 86400000) + 1) / 7);
                return y + "-W" + ("0" + w).slice(-2);
            }
            function admReqUsableDate(v) {
                return /^\d{4}-\d{2}-\d{2}$/.test(v) && parseInt(v.substring(0, 4), 10) >= 1900;
            }
            var admReqPeriodDate = "";
            function admReqActivityDate() {
                if (admReqPeriodDate !== "") { return admReqPeriodDate; }
                var v = $("#rqa_begin").val();
                return admReqUsableDate(v) ? v : "";
            }
            function admReqFillPeriod(field, v) {
                var jd = new Date(v + "T00:00:00");
                var k = field.attr("data-kind");
                if (k === "month") { field.val(v.substring(0, 7)); }
                else if (k === "week") { field.val(admReqIsoWeek(jd)); }
                else if (k === "year") { field.val(v.substring(0, 4)); }
                else if (k === "quarter") {
                    field.val(v.substring(0, 4));
                    field.closest(".input-group").find(".adm-req-period-quarter")
                        .val(String(Math.floor(jd.getMonth() / 3) + 1));
                }
                else { field.val(v); }
            }
            $(".adm-req-period[data-kind]").each(function () {
                if ($(this).val() === "" || $(this).closest("tr").is("[data-new]")) { $(this).attr("data-auto", "1"); }
            });
            $(".adm-req-period, .adm-req-period-quarter").on("input change", function () {
                $(this).closest("tr").find(".adm-req-period").removeAttr("data-auto");
            });
            $("#rqa_begin, #rqa_end, #rqa_certificate_date").on("change.reqcredit", function () {
                var v = $(this).val();
                if (!admReqUsableDate(v)) { return; }
                admReqPeriodDate = v;
                $(".adm-req-period[data-auto]").each(function () { admReqFillPeriod($(this), v); });
            });
            // Credits are entered to a hundredth, which is what the field validates against and what
            // its spin buttons and arrow keys would step by. A person counts in half hours, so a step of
            // those moves to the next half - 6 to 6.5, 6.25 to 6.5 - while typing still takes any value.
            // A spin button or arrow key raises an input event without an inputType, which is how it is
            // told from typing and pasting; the browser has moved the value by one step, and that is the
            // direction taken.
            $("input[data-credit-step], #rqa_attendance").each(function () {
                var field = $(this);
                var unit = parseFloat(field.attr("data-credit-step")) || 0.5;
                var remember = function () { field.data("prev", parseFloat(field.val())); };
                remember();
                field.on("input", function (e) {
                    if (e.originalEvent && e.originalEvent.inputType) { remember(); return; }
                    var now = parseFloat(field.val());
                    var before = field.data("prev");
                    if (isNaN(before)) { before = 0; }
                    if (!isNaN(now) && Math.abs(Math.abs(now - before) - 0.01) < 0.0005) {
                        var next = now > before
                            ? (Math.floor(before / unit + 1e-9) + 1) * unit
                            : (Math.ceil(before / unit - 1e-9) - 1) * unit;
                        field.val(Math.max(0, Math.round(next * 100) / 100));
                    }
                    remember();
                });
            });
            $("#adm_req_add_credit").on("change", function () {
                var id = $(this).val();
                if (id === "") { return; }
                var row = $("#adm_req_credit_" + id).prop("hidden", false);
                var parent = row.attr("data-parent");
                if (parent) {
                    // A part is entered under its parent, which therefore has to be on show.
                    $("#adm_req_credit_" + parent).prop("hidden", false);
                    $(this).find("option[value=\'" + parent + "\']").remove();
                }
                var period = row.find(".adm-req-period");
                var v = admReqActivityDate();
                if (v !== "" && (period.val() === "" || period.is("[data-auto]"))) {
                    admReqFillPeriod(period, v);
                }
                var claimed = $("#credit_" + id);
                if (claimed.val() === "" && $("#rqa_attendance").val() !== "") {
                    claimed.val($("#rqa_attendance").val());
                }
                $(this).find("option[value=\'" + id + "\']").remove();
                $(this).val("");
                if ($(this).find("option").length <= 1) { $("#adm_req_add_credit_wrap").hide(); }
            });
        ', true);

        if ($isAdmin) {
            $form->addSelectBox('rqa_status', $gL10n->get('PLG_REQUIREMENTS_STATUS'), array(
                'draft' => $gL10n->get('PLG_REQUIREMENTS_STATUS_DRAFT'),
                'submitted' => $gL10n->get('PLG_REQUIREMENTS_STATUS_SUBMITTED'),
                'withdrawn' => $gL10n->get('PLG_REQUIREMENTS_STATUS_WITHDRAWN')
            ), array(
                'defaultValue' => (string) $activity->getValue('rqa_status') ?: 'submitted',
                'showContextDependentFirstEntry' => false,
                'property' => $choiceProperty
            ));
        }

        if (!$readOnly) {
            $form->addSubmitButton('adm_button_save', $gL10n->get('SYS_SAVE'), array('icon' => 'bi-check-lg'));
        }

        $this->assignCertificates($form, $activity, $filesEnabled, $readOnly);

        $this->assignSmartyVariable('readOnly', $readOnly);
        $this->assignSmartyVariable('creditFields', $creditFields);
        // The decisions on the credits, read-only: they are the reviewer's, made on the review page.
        $showReview = false;
        foreach ($creditFields as $field) {
            $showReview = $showReview || $field['reviewStatus'] !== '' || $field['acceptedValue'] !== '';
        }
        $this->assignSmartyVariable('showReview', $showReview);
        $this->assignSmartyVariable('showActivityStatus', $isAdmin);
        $this->assignSmartyVariable('lockedByReview', $activityUUID !== '' && $readOnly && $activity->isLockedByReview());
        if ($activityUUID !== '') {
            $this->addReviewMenuItems($activity);
        }
        $this->assignSmartyVariable('userCreatedName', $activity->getNameOfCreatingUser());
        $this->assignSmartyVariable('userCreatedTimestamp', $activity->getValue('rqa_timestamp_create'));
        $this->assignSmartyVariable('lastUserEditedName', $activity->getNameOfLastEditingUser());
        $this->assignSmartyVariable('lastUserEditedTimestamp', $activity->getValue('rqa_timestamp_change'));
        $form->addToHtmlPage();
        $gCurrentSession->addFormObject($form);
    }

    /**
     * The review actions of an activity in the page-functions menu of its form, for its member.
     */
    private function addReviewMenuItems(Activity $activity): void
    {
        global $gDb, $gL10n;

        if ((int) $activity->getValue('rqa_user_id') !== self::currentUserId()) {
            return;
        }
        $actions = (new ReviewService($gDb))->activityActions((int) $activity->getValue('rqa_id'));
        foreach (array(
            'submit' => array('submit-activity', 'bi-clipboard-check', 'PLG_REQUIREMENTS_REVIEW_SUBMIT_ACTIVITY'),
            'resubmit' => array('resubmit', 'bi-reply', 'PLG_REQUIREMENTS_REVIEW_RESUBMIT'),
            'reReview' => array('rereview', 'bi-arrow-repeat', 'PLG_REQUIREMENTS_REVIEW_REREVIEW')
        ) as $flag => [$action, $icon, $label]) {
            if ($actions[$flag]) {
                $this->addPageFunctionsMenuItem('menu_item_requirements_review_' . $action, $gL10n->get($label),
                    $this->pageUrl('index.php', array('mode' => 'review', 'action' => $action,
                        'uuid' => (string) $activity->getValue('rqa_uuid'))), $icon);
            }
        }
    }

    /**
     * The member's reviews that are not over, and the periods they still have to submit, each with
     * what can be done about it.
     *
     * @return array<int,array<string,mixed>>
     * @throws Exception
     */
    private function reviewAgenda(int $userId): array
    {
        global $gDb, $gL10n, $gSettingsManager;

        $reviews = new ReviewService($gDb);
        $agenda = $reviews->memberAgenda($userId);
        $notifier = new ReviewNotifier($gDb, $reviews);
        $format = static fn(?string $ymd): string => $ymd === null || $ymd === '' ? ''
            : \DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10))->format($gSettingsManager->getString('system_date'));

        $items = array();
        foreach ($agenda['reviews'] as $row) {
            $review = new Review($gDb);
            $review->setArray($row);
            $status = (string) $row['rrv_status'];
            $id = 'adm_req_agenda_' . $row['rrv_uuid'];
            $actions = array();
            if ($status === Review::STATUS_REQUESTED) {
                $actions[] = array('label' => $gL10n->get('PLG_REQUIREMENTS_REVIEW_SHARE'), 'icon' => 'bi-share',
                    'url' => $this->pageUrl('index.php', array('mode' => 'review', 'action' => 'share', 'review' => $row['rrv_uuid'])));
            }
            if ($status === Review::STATUS_CLARIFICATION) {
                $actions[] = array('label' => $gL10n->get('PLG_REQUIREMENTS_REVIEW_RESUBMIT'), 'icon' => 'bi-reply',
                    'url' => $this->pageUrl('index.php', array('mode' => 'review', 'action' => 'resubmit', 'review' => $row['rrv_uuid'])));
            }
            if ((string) $row['rrv_kind'] === Review::KIND_SUBMISSION
                && in_array($status, array(Review::STATUS_OPEN, Review::STATUS_CLARIFICATION), true)) {
                $actions[] = array('label' => $gL10n->get('PLG_REQUIREMENTS_REVIEW_WITHDRAW'), 'icon' => 'bi-x-circle',
                    'confirm' => $gL10n->get('PLG_REQUIREMENTS_REVIEW_WITHDRAW_CONFIRM'),
                    'dataHref' => 'callUrlHideElement(\'' . $id . '\', \''
                        . $this->pageUrl('index.php', array('mode' => 'review-withdraw', 'review' => $row['rrv_uuid'])) . '\', \''
                        . $GLOBALS['gCurrentSession']->getCsrfToken() . '\', \'admReqReloadPage\')');
            }
            $due = (string) ($row['rrv_due_date'] ?? '');
            $items[] = array(
                'id' => $id,
                'label' => SecurityUtils::encodeHTML($notifier->scopeLabel($review)),
                'statusText' => $gL10n->get('PLG_REQUIREMENTS_REVIEW_STATE_' . strtoupper($status)),
                'statusClass' => $status === Review::STATUS_CLARIFICATION || $status === Review::STATUS_REQUESTED ? 'text-bg-warning' : 'text-bg-primary',
                'due' => $format($due),
                'overdue' => $due !== '' && $due < DATE_NOW,
                'message' => SecurityUtils::encodeHTML((string) ($row['rrv_message'] ?? '')),
                'actions' => $actions
            );
        }
        foreach ($agenda['due'] as $due) {
            $items[] = array(
                'id' => 'adm_req_agenda_due_' . $due['type']['rqt_id'] . '_' . str_replace('-', '', $due['periodStart']),
                'label' => SecurityUtils::encodeHTML((string) $due['type']['rqt_name'] . ' – ' . $due['periodLabel']),
                'statusText' => $gL10n->get('PLG_REQUIREMENTS_REVIEW_NOT_SUBMITTED'),
                'statusClass' => $due['overdue'] ? 'text-bg-danger' : 'text-bg-warning',
                'due' => $format($due['dueDate']),
                'overdue' => $due['overdue'],
                'message' => '',
                'actions' => array(array('label' => $gL10n->get('PLG_REQUIREMENTS_REVIEW_SUBMIT_PERIOD'), 'icon' => 'bi-clipboard-check',
                    'url' => $this->pageUrl('index.php', array('mode' => 'review', 'action' => 'submit-period',
                        'requirement' => $due['type']['rqt_uuid'], 'period' => $due['periodStart']))))
            );
        }
        return $items;
    }

    /**
     * The review of a credited period in its group heading: what it stands at, or the action that
     * submits it - for the member's own list only, and only for a requirement whose periods are
     * submitted.
     */
    private function periodReviewAction(array $row): string
    {
        global $gDb, $gL10n;

        if ($row['rac_id'] === null || (int) $row['rqa_user_id'] !== self::currentUserId() || !ReviewService::isEnabled()
            || (string) $row['rqt_period_anchor'] !== 'calendar') {
            return '';
        }
        $typeId = (int) $row['rqt_id'];
        $key = $typeId . '|' . $row['rac_period_reference'];
        if (isset($this->periodActionCache[$key])) {
            return $this->periodActionCache[$key];
        }

        $reviews = new ReviewService($gDb);
        $type = new RequirementType($gDb, $typeId);
        $html = '';
        if ((int) $type->getValue('rqt_parent_id') === 0) {
            [$start] = FulfilmentService::periodFor($type, ReviewService::date((string) $row['rac_period_reference']));
            $review = $reviews->findActive(array('rrv_user_id' => self::currentUserId(),
                'rrv_requirement_type_id' => $typeId, 'rrv_period_reference' => $start->format('Y-m-d')));
            if ($review !== null) {
                $status = (string) $review->getValue('rrv_status');
                $html = '<span class="badge ' . ($status === Review::STATUS_OPEN ? 'text-bg-primary' : 'text-bg-warning') . '">'
                    . SecurityUtils::encodeHTML($gL10n->get('PLG_REQUIREMENTS_REVIEW_STATE_' . strtoupper($status))) . '</span>';
            } elseif (in_array($reviews->effectiveMode($typeId), ReviewService::PERIOD_SUBMISSION_MODES, true)) {
                $html = '<a class="btn btn-sm btn-outline-primary py-0" href="' . $this->pageUrl('index.php', array(
                    'mode' => 'review', 'action' => 'submit-period',
                    'requirement' => (string) $type->getValue('rqt_uuid'), 'period' => $start->format('Y-m-d')
                )) . '"><i class="bi bi-clipboard-check"></i> '
                    . SecurityUtils::encodeHTML($gL10n->get('PLG_REQUIREMENTS_REVIEW_SUBMIT_PERIOD')) . '</a>';
            }
        }
        return $this->periodActionCache[$key] = $html;
    }

    /**
     * The read-only view of an activity for the pop-up of the review page: everything a reviewer
     * needs to judge it, and nothing they may not see - only the credits they review, with the
     * certificates. No form and no change history.
     *
     * @throws Exception
     */
    public function viewHtml(string $activityUuid, string $requirementUuid = ''): string
    {
        global $gDb, $gL10n, $gSettingsManager;

        $activity = new Activity($gDb);
        $activity->readDataByUuid($activityUuid);
        if ((int) $activity->getValue('rqa_id') === 0 || !$activity->isVisible()) {
            throw new Exception('SYS_NO_RIGHTS');
        }
        $activityId = (int) $activity->getValue('rqa_id');
        $full = $activity->isOwnedOrAdministered();
        $reviewable = $full ? null : (new ReviewService($gDb))->reviewableCreditIds($activityId, null, false);

        $format = static fn(string $ymd): string => $ymd === '' ? ''
            : \DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10))->format($gSettingsManager->getString('system_date'));
        $date = $format((string) $activity->getValue('rqa_begin_date', 'database'));
        $time = (string) $activity->getValue('rqa_begin_time', 'database');
        if ($time !== '') {
            $date .= ' ' . substr($time, 0, 5);
        }
        $end = (string) $activity->getValue('rqa_end_date', 'database');
        if ($end !== '') {
            $date .= ' – ' . $format($end);
            $endTime = (string) $activity->getValue('rqa_end_time', 'database');
            if ($endTime !== '') {
                $date .= ' ' . substr($endTime, 0, 5);
            }
        }

        $member = new User($gDb, $GLOBALS['gProfileFields'], (int) $activity->getValue('rqa_user_id'));
        $fields = array(
            'SYS_MEMBER' => SecurityUtils::encodeHTML($member->readableName()),
            'PLG_REQUIREMENTS_PROVIDER' => SecurityUtils::encodeHTML((string) $activity->getValue('rqa_provider_name')),
            'SYS_DATE' => SecurityUtils::encodeHTML($date),
            'PLG_REQUIREMENTS_LOCATION' => nl2br(SecurityUtils::encodeHTML((string) $activity->getValue('rqa_location', 'database'))),
            'PLG_REQUIREMENTS_ATTENDANCE' => (float) $activity->getValue('rqa_attendance') > 0 ? self::formatCredits($activity->getValue('rqa_attendance')) : '',
            'PLG_REQUIREMENTS_CERTIFICATE_DATE' => $format((string) $activity->getValue('rqa_certificate_date', 'database')),
            'SYS_WEBSITE' => (string) $activity->getValue('rqa_url', 'database') === '' ? ''
                : '<a href="' . SecurityUtils::encodeHTML((string) $activity->getValue('rqa_url', 'database')) . '" target="_blank" rel="noopener">'
                    . SecurityUtils::encodeHTML((string) $activity->getValue('rqa_url', 'database')) . '</a>',
            'SYS_DESCRIPTION' => nl2br(SecurityUtils::encodeHTML((string) $activity->getValue('rqa_description', 'database'))),
            'SYS_COMMENT' => nl2br(SecurityUtils::encodeHTML((string) $activity->getValue('rqa_comments', 'database')))
        );

        $html = '<div class="modal-header"><h3 class="modal-title">' . SecurityUtils::encodeHTML((string) $activity->getValue('rqa_title'))
            . '</h3><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="' . $gL10n->get('SYS_CLOSE') . '"></button></div>'
            . '<div class="modal-body"><dl class="row mb-3">';
        foreach ($fields as $label => $value) {
            if (trim(strip_tags($value)) === '') {
                continue;
            }
            $html .= '<dt class="col-sm-4">' . $gL10n->get($label) . '</dt><dd class="col-sm-8">' . $value . '</dd>';
        }
        $html .= '</dl>';

        $credits = $gDb->getArrayFromSql(
            'SELECT rac.*, rqt.rqt_name, rqt.rqt_uuid, rqt.rqt_usr_id, rqt.rqt_period_anchor, rqt.rqt_period_unit
               FROM ' . \AdmidioPlugin\Requirements\Database\RequirementsTables::activityCredits() . ' AS rac
         INNER JOIN ' . \AdmidioPlugin\Requirements\Database\RequirementsTables::requirementTypes() . ' AS rqt ON rqt.rqt_id = rac.rac_requirement_type_id
              WHERE rac.rac_activity_id = ?
           ORDER BY rqt.rqt_sequence, rqt.rqt_name',
            array($activityId)
        );
        $html .= '<h4 class="h6">' . $gL10n->get('PLG_REQUIREMENTS_ACTIVITY_CREDITS') . '</h4>'
            . '<table class="table table-sm"><thead><tr><th>' . $gL10n->get('PLG_REQUIREMENTS_REQUIREMENT_TYPE') . '</th><th>'
            . $gL10n->get('PLG_REQUIREMENTS_CREDITED_PERIOD') . '</th><th class="text-end">' . $gL10n->get('PLG_REQUIREMENTS_CREDITS_CLAIMED')
            . '</th><th class="text-end">' . $gL10n->get('PLG_REQUIREMENTS_CREDITS_ACCEPTED') . '</th><th>'
            . $gL10n->get('PLG_REQUIREMENTS_REVIEW') . '</th></tr></thead><tbody>';
        foreach ($credits as $credit) {
            if ($reviewable !== null && !in_array((int) $credit['rac_id'], $reviewable, true)) {
                continue;
            }
            $status = (string) ($credit['rac_review_status'] ?? '');
            $html .= '<tr' . ($requirementUuid !== '' && $credit['rqt_uuid'] === $requirementUuid ? ' class="table-active"' : '') . '><td>'
                . SecurityUtils::encodeHTML((string) $credit['rqt_name']) . '</td><td>'
                . SecurityUtils::encodeHTML(self::periodText($credit)) . '</td><td class="text-end">'
                . self::formatCredits($credit['rac_credits_claimed']) . '</td><td class="text-end">'
                . ($credit['rac_credits_accepted'] === null ? '&ndash;' : self::formatCredits($credit['rac_credits_accepted'])) . '</td><td>'
                . ($status === '' ? '' : '<span class="badge ' . ReviewPresenter::creditStatusClass($status) . '">'
                    . SecurityUtils::encodeHTML($gL10n->get(ReviewNotifier::creditStatusLabelKey($status))) . '</span>')
                . ((string) ($credit['rac_review_comment'] ?? '') === '' ? ''
                    : '<div class="small">' . nl2br(SecurityUtils::encodeHTML((string) $credit['rac_review_comment'])) . '</div>')
                . '</td></tr>';
        }
        $html .= '</tbody></table>';

        if (ActivityFileService::isEnabled()) {
            $files = (new ActivityFileService($gDb))->listForActivities(array($activityId))[$activityId] ?? array();
            if ($files !== array()) {
                $html .= '<h4 class="h6">' . $gL10n->get('PLG_REQUIREMENTS_FILES') . '</h4><ul class="list-unstyled">';
                foreach ($files as $file) {
                    $html .= '<li><i class="bi bi-paperclip"></i> <a href="' . $this->pageUrl('file.php', array('uuid' => $file['raf_uuid']))
                        . '">' . SecurityUtils::encodeHTML((string) $file['raf_name']) . '</a></li>';
                }
                $html .= '</ul>';
            }
        }
        return $html . '</div>';
    }

    /**
     * The form of a review action of the member: submitting an activity or a period, sharing what a
     * reviewer asked for, asking for a new decision, or answering a question. It says what the
     * action covers, takes a message - the reason, for a new decision - and, where the settings let
     * the member choose, the reviewer.
     *
     * @throws Exception|\Smarty\Exception
     */
    public function createReviewForm(string $action, string $activityUuid, string $reviewUuid, string $requirementUuid, string $period): void
    {
        global $gDb, $gL10n, $gCurrentSession;

        if (!ReviewService::isEnabled()) {
            throw new Exception('SYS_NO_RIGHTS');
        }
        $reviews = new ReviewService($gDb);
        $notifier = new ReviewNotifier($gDb, $reviews);

        $scope = '';
        $description = '';
        $again = false;
        switch ($action) {
            case 'submit-activity':
            case 'rereview':
            case 'resubmit':
                if ($activityUuid !== '') {
                    $activity = new Activity($gDb);
                    $activity->readDataByUuid($activityUuid);
                    if ((int) $activity->getValue('rqa_id') === 0 || (int) $activity->getValue('rqa_user_id') !== self::currentUserId()) {
                        throw new Exception('SYS_NO_RIGHTS');
                    }
                    $scope = (string) $activity->getValue('rqa_title');
                    break;
                }
                // Answering the questions of a whole review.
            case 'share':
                $review = new Review($gDb);
                $review->readDataByUuid($reviewUuid);
                if ((int) $review->getValue('rrv_id') === 0 || (int) $review->getValue('rrv_user_id') !== self::currentUserId()) {
                    throw new Exception('SYS_NO_RIGHTS');
                }
                $scope = $notifier->scopeLabel($review);
                $description = (string) $review->getValue('rrv_message');
                break;
            case 'submit-period':
                $type = new RequirementType($gDb);
                $type->readDataByUuid($requirementUuid);
                if ((int) $type->getValue('rqt_id') === 0 || $period === '') {
                    throw new Exception('SYS_INVALID_PAGE_VIEW');
                }
                [$periodStart, $periodEnd, $label] = FulfilmentService::periodFor($type, ReviewService::date($period));
                $scope = (string) $type->getValue('rqt_name') . ' – ' . $label;
                // Everything of the period is decided: submitting it again asks for a new decision,
                // which needs the member's arguments.
                $state = $reviews->periodState($type, self::currentUserId(), $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d'));
                $again = $state['undecided'] === 0 && $state['decided'] > 0;
                break;
            default:
                throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $titles = array(
            'submit-activity' => 'PLG_REQUIREMENTS_REVIEW_SUBMIT_ACTIVITY',
            'submit-period' => 'PLG_REQUIREMENTS_REVIEW_SUBMIT_PERIOD',
            'share' => 'PLG_REQUIREMENTS_REVIEW_SHARE',
            'rereview' => 'PLG_REQUIREMENTS_REVIEW_REREVIEW',
            'resubmit' => 'PLG_REQUIREMENTS_REVIEW_RESUBMIT'
        );
        $this->setHtmlID('adm_requirements_review_action');
        $this->setHeadline($gL10n->get($titles[$action]));

        $form = new FormPresenter(
            'adm_requirements_review_action_form',
            'requirements.review.action.tpl',
            $this->pageUrl('index.php', array_filter(array('mode' => 'review-save', 'action' => $action, 'uuid' => $activityUuid,
                'review' => $reviewUuid, 'requirement' => $requirementUuid, 'period' => $period))),
            $this
        );
        $needsReason = $action === 'rereview' || $again;
        $form->addMultilineTextInput('message', $gL10n->get($needsReason ? 'PLG_REQUIREMENTS_REVIEW_REASON' : 'SYS_MESSAGE'),
            '', 4, array('property' => $needsReason ? FormPresenter::FIELD_REQUIRED : FormPresenter::FIELD_DEFAULT));
        $hasReviewer = in_array($action, array('submit-activity', 'submit-period'), true)
            && ReviewPresenter::addReviewerChoice($form, $reviews);
        $form->addSubmitButton('adm_button_save', $gL10n->get($titles[$action]), array('icon' => 'bi-check-lg'));

        $this->assignSmartyVariable('scope', SecurityUtils::encodeHTML($scope));
        $this->assignSmartyVariable('actionHelp', $gL10n->get($again
            ? 'PLG_REQUIREMENTS_REVIEW_SUBMIT_PERIOD_AGAIN_HELP' : $titles[$action] . '_HELP'));
        $this->assignSmartyVariable('requestMessage', nl2br(SecurityUtils::encodeHTML($description)));
        $this->assignSmartyVariable('hasReviewer', $hasReviewer);
        $form->addToHtmlPage();
        $gCurrentSession->addFormObject($form);
    }

    /**
     * Combine a stored date and time into the "Y-m-d H:i" value a datetime form field expects.
     */
    /**
     * The "certificates" card: what is already attached, and the field that attaches more.
     *
     * A new activity has no id yet, so it has no files to list - but its upload field is still
     * offered, because `index.php?mode=save` creates the activity first and attaches afterwards,
     * inside the same request. Asking the member to save and come back would be a worse answer to
     * a form they have already filled in.
     *
     * @throws Exception
     */
    private function assignCertificates(
        FormPresenter $form,
        Activity $activity,
        bool $filesEnabled,
        bool $readOnly
    ): void {
        global $gDb, $gL10n;

        $this->assignSmartyVariable('showFiles', $filesEnabled);
        $this->assignSmartyVariable('files', array());
        $this->assignSmartyVariable('filesUploadable', false);
        if (!$filesEnabled) {
            return;
        }

        $activityId = (int) $activity->getValue('rqa_id');
        $files = array();
        if ($activityId > 0) {
            foreach ((new ActivityFileService($gDb))->listForActivity($activityId) as $file) {
                $rowId = 'adm_requirements_file_' . $file['raf_uuid'];
                $files[] = array(
                    'id' => $rowId,
                    'name' => SecurityUtils::encodeHTML((string) $file['raf_name']),
                    'size' => FileSystemUtils::getHumanReadableBytes((int) $file['raf_size']),
                    'url' => $this->pageUrl('file.php', array('uuid' => $file['raf_uuid'])),
                    'deleteAction' => $readOnly ? null : $this->deleteAction(
                        $rowId,
                        $this->pageUrl('index.php', array(
                            'mode' => 'file-delete',
                            'uuid' => (string) $activity->getValue('rqa_uuid'),
                            'file' => $file['raf_uuid']
                        )),
                        $gL10n->get('SYS_WANT_DELETE_ENTRY', array($file['raf_name']))
                    )
                );
            }
        }

        if (!$readOnly) {
            // The types this organization allows, not every type the plugin could store, so the
            // file picker offers what the upload would actually accept.
            $allowed = ActivityFileService::allowedMimeTypes();
            $form->addFileUpload('adm_requirements_files', $gL10n->get('PLG_REQUIREMENTS_FILES_ADD'), array(
                'enableMultiUploads' => true,
                'multiUploadLabel' => $gL10n->get('PLG_REQUIREMENTS_FILES_ADD_ANOTHER'),
                'allowedMimeTypes' => array_keys($allowed)
            ));
            // Certificates dropped anywhere on the card go into the file fields: the first empty one, and
            // a new one (the "attach another" button) once all are taken. The card shows where the drop
            // will land while a file is dragged over it.
            $this->addJavascript('
                (function () {
                    var card = $("#adm_req_files_card");
                    function emptyInput() {
                        return card.find("input[type=file][name=\'userfile[]\']").filter(function () {
                            return this.files.length === 0;
                        }).first();
                    }
                    function hasFiles(e) {
                        var types = e.originalEvent.dataTransfer ? e.originalEvent.dataTransfer.types : [];
                        return Array.prototype.indexOf.call(types, "Files") >= 0;
                    }
                    card.on("dragenter dragover", function (e) {
                        if (hasFiles(e)) {
                            e.preventDefault();
                            card.addClass("adm-req-files-over");
                        }
                    }).on("dragleave", function (e) {
                        if (!card[0].contains(e.relatedTarget)) {
                            card.removeClass("adm-req-files-over");
                        }
                    }).on("drop", function (e) {
                        e.preventDefault();
                        card.removeClass("adm-req-files-over");
                        Array.prototype.forEach.call(e.originalEvent.dataTransfer.files, function (file) {
                            var input = emptyInput();
                            if (input.length === 0) {
                                $("#btn_add_attachment_adm_requirements_files").trigger("click");
                                input = emptyInput();
                            }
                            if (input.length > 0) {
                                var transfer = new DataTransfer();
                                transfer.items.add(file);
                                input[0].files = transfer.files;
                            }
                        });
                    });
                    // A file dropped beside the card would make the browser open it and leave the form.
                    $(document).on("dragover drop", function (e) {
                        if (!$(e.target).closest("#adm_req_files_card").length) { e.preventDefault(); }
                    });
                })();
            ', true);
            $form->addDescription('adm_requirements_files_help', $gL10n->get(
                'PLG_REQUIREMENTS_FILES_ADD_HELP',
                array(
                    implode(', ', $allowed),
                    (int) RequirementsPlugin::setting(ActivityFileService::SETTING_MAX_SIZE),
                    (int) RequirementsPlugin::setting(ActivityFileService::SETTING_MAX_COUNT)
                )
            ));
        }

        $this->assignSmartyVariable('files', $files);
        $this->assignSmartyVariable('filesUploadable', !$readOnly);
        $this->assignSmartyVariable('filesNone', $gL10n->get('PLG_REQUIREMENTS_FILES_NONE'));
    }

    private static function dateTimeValue(string $date, string $time): string
    {
        if ($date === '') {
            return '';
        }
        return $date . ' ' . ($time === '' ? '00:00' : substr($time, 0, 5));
    }
}
