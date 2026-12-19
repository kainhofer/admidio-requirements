<?php
namespace AdmidioPlugin\Requirements\Tests\Integration;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\UI\Component\ListActions;
use AdmidioPlugin\Requirements\Presenter\ActivityPresenter;
use AdmidioPlugin\Requirements\RequirementsPlugin;
use AdmidioPlugin\Requirements\Tests\Support\RequirementsDatabaseTestCase;

require_once dirname(__DIR__) . '/Support/RequirementsDatabaseTestCase.php';

/**
 * Whose activities the activity list shows. Everybody sees their own by default, administrators
 * included; an administrator may choose another member or all members, and a list of several
 * members carries no group totals, because a sum over several people says nothing about any of them.
 */
final class ActivityListScopeTest extends RequirementsDatabaseTestCase
{
    /** @var array{usr_id:int,usr_uuid:string,rol_id:int} the member whose activities are not the administrator's */
    private array $member;

    /** The id of the administrator the tests run as. */
    private int $adminId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // plugin.php only registers; requiring it twice would stack the callbacks. Another test class
        // of the same run may have required it already.
        if (!Hooks::hasFilter(ListActions::HOOK)) {
            require dirname(__DIR__, 2) . '/plugin.php';
        }
    }

    protected function setUp(): void
    {
        global $gCurrentUser;

        parent::setUp();

        // The page refuses to open while the installed version is older than the plugin's.
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/plugin.json'), true);
        PluginRegistry::setInstallations(array(
            RequirementsPlugin::ID => array('comId' => 1, 'version' => (string) $manifest['version'])
        ));

        $this->adminId = (int) $gCurrentUser->getValue('usr_id');
        $this->member = $this->createMember('req_scope_member');
        $type = $this->createRequirement('CPD', $this->member['rol_id'], 10.0);
        $this->createCreditedActivity($this->member['usr_id'], $type, '2026-03-01', 6.0);
        $this->createCreditedActivity($this->adminId, $type, '2026-03-02', 4.0);
    }

    public function testAnAdministratorSeesTheirOwnActivitiesByDefault(): void
    {
        $data = $this->listData();

        $this->assertSame(array('Course on 2026-03-02'), $this->titles($data));
        $this->assertNotSame('', $data[0]['groupTotal'], 'A list of one member keeps its group totals.');
    }

    public function testAnAdministratorMayChooseAllMembersWithoutGroupTotals(): void
    {
        $data = $this->listData(array('allMembers' => true));

        $this->assertSame(array('Course on 2026-03-01', 'Course on 2026-03-02'), $this->titles($data));
        $this->assertSame(array('', ''), array_column($data, 'groupTotal'));
        $this->assertSame(array('', ''), array_column($data, 'groupCredits'));
        $this->assertSame(array('', ''), array_column($data, 'groupAction'));
    }

    public function testAnAdministratorMayChooseAnotherMember(): void
    {
        $data = $this->listData(array('user' => $this->memberUuid()));

        $this->assertSame(array('Course on 2026-03-01'), $this->titles($data));
        $this->assertNotSame('', $data[0]['groupTotal']);
    }

    public function testAMemberSeesOnlyTheirOwnActivitiesWhateverTheyAskFor(): void
    {
        global $gCurrentOrgId;

        $user = $this->loadUserInOrganization($this->member['usr_id'], (int) $gCurrentOrgId);

        $data = $this->withCurrentUser($user, (int) $gCurrentOrgId, true, function (): array {
            return array(
                $this->titles($this->listData(array('allMembers' => true))),
                $this->titles($this->listData(array('user' => $this->adminUuid())))
            );
        });

        $this->assertSame(array(array('Course on 2026-03-01'), array('Course on 2026-03-01')), $data);
    }

    /**
     * The contact list offers an administrator the requirements of each current member of the
     * organization, as a link to the activity list of that member.
     */
    public function testTheContactListLinksAnAdministratorToTheRequirementsOfAMember(): void
    {
        $actions = ListActions::filter('contacts', array(), array(
            'usr_uuid' => $this->memberUuid(), 'member_this_orga' => 1
        ));

        $this->assertSame(array('requirements_member'), array_column($actions, 'id'));
        $this->assertStringContainsString('mode=list', $actions[0]['url']);
        $this->assertStringContainsString('user=' . $this->memberUuid(), $actions[0]['url']);
        $this->assertNotSame('', $actions[0]['tooltip']);
    }

    /**
     * No action for a contact who is not a current member, in another list, or for a member who may
     * not administer the plugin.
     */
    public function testTheContactListActionIsOnlyThereWhereItLeadsSomewhere(): void
    {
        global $gCurrentOrgId;

        $member = array('usr_uuid' => $this->memberUuid(), 'member_this_orga' => 1);
        $this->assertSame(array(), ListActions::filter('contacts', array(), array('member_this_orga' => 0) + $member));
        $this->assertSame(array(), ListActions::filter('roles', array(), $member));

        $user = $this->loadUserInOrganization($this->member['usr_id'], (int) $gCurrentOrgId);
        $actions = $this->withCurrentUser($user, (int) $gCurrentOrgId, true, function () use ($member): array {
            return ListActions::filter('contacts', array(), $member);
        });
        $this->assertSame(array(), $actions);
    }

    /**
     * The bars of another member's overview lead to that member's activities, not to the user's own.
     */
    public function testTheOverviewOfAnotherMemberLinksToTheirActivities(): void
    {
        $overview = array(array(
            'typeId' => 1, 'shortName' => 'CPD', 'requirement' => 'CPD',
            'periods' => array(array('periodReference' => '2026-01-01'))
        ));
        $types = array(array('rqt_id' => 1, 'rqt_uuid' => 'type-uuid', 'rqt_parent_id' => 0));
        $plugin = PluginRegistry::get(RequirementsPlugin::ID);

        $own = ActivityPresenter::linkOverview($overview, $types, $plugin);
        $other = ActivityPresenter::linkOverview($overview, $types, $plugin, $this->memberUuid());

        $this->assertStringNotContainsString('user=', $own[0]['periods'][0]['url']);
        $this->assertStringContainsString('user=' . $this->memberUuid(), $other[0]['periods'][0]['url']);
    }

    /**
     * The rows of the activity table, grouped by credited period, sorted by date.
     *
     * @param array<string,mixed> $filters the filters to set on top of an empty filter bar
     * @return array<int,array<string,mixed>>
     */
    private function listData(array $filters = array()): array
    {
        global $gCurrentSession;

        $filters = array_merge(array(
            'requirement' => '', 'period' => '', 'periodTo' => '', 'user' => '', 'allMembers' => false,
            'query' => '', 'provider' => '', 'creditedFrom' => '', 'creditedTo' => '',
            'group' => 'period', 'granularity' => 'year'
        ), $filters);

        // A page needs a session for its CSRF token, and the tests run without one. The stand-in is
        // only there while the page is built: Admidio uses other methods of a session it finds.
        $previousSession = $gCurrentSession;
        $gCurrentSession = new class {
            /** A fixed token: nothing in these tests submits a form. */
            public function getCsrfToken(): string
            {
                return 'test-token';
            }
        };
        try {
            return (new ActivityPresenter())->listData($filters, array(array('date', 'asc')), 0, -1)['data'];
        } finally {
            $gCurrentSession = $previousSession;
        }
    }

    /**
     * The activity titles of the rows, taken out of the link they are shown as.
     *
     * @param array<int,array<string,mixed>> $data rows as listData() returns them
     * @return array<int,string>
     */
    private function titles(array $data): array
    {
        return array_map(static fn(array $row): string => strip_tags((string) $row['title']), $data);
    }

    /** The UUID of the member whose activities are not the administrator's. */
    private function memberUuid(): string
    {
        return (string) $this->getDatabase()->queryPrepared(
            'SELECT usr_uuid FROM ' . TBL_USERS . ' WHERE usr_id = ?',
            array($this->member['usr_id'])
        )->fetchColumn();
    }

    /** The UUID of the administrator the tests run as. */
    private function adminUuid(): string
    {
        return (string) $this->getDatabase()->queryPrepared(
            'SELECT usr_uuid FROM ' . TBL_USERS . ' WHERE usr_id = ?',
            array($this->adminId)
        )->fetchColumn();
    }
}
