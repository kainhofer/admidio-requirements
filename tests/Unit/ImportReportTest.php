<?php
namespace AdmidioPlugin\Requirements\Tests\Unit;

use AdmidioPlugin\Requirements\Presenter\ImportPresenter;
use AdmidioPlugin\Requirements\Service\ImportRowException;
use AdmidioPlugin\Requirements\Tests\Unit\Support\RequirementsUnitTestCase;

require_once __DIR__ . '/Support/RequirementsUnitTestCase.php';

/**
 * How the rows of an import that failed are presented.
 *
 * A failed row is only useful if somebody can act on it. In an attendance list of several hundred
 * rows the same few names fail again and again - a member registered under another name, two
 * accounts of one person - so the page lists each name once with all its rows.
 */
final class ImportReportTest extends RequirementsUnitTestCase
{
    public function testAMissingNameIsListedOnceWithAllItsRows(): void
    {
        $rows = array(
            self::failed(3, 'Seminar A', ImportRowException::MEMBER_NOT_FOUND, 'Erika Example'),
            self::ok(4),
            self::failed(9, 'Seminar B', ImportRowException::MEMBER_NOT_FOUND, 'Erika Example'),
            self::failed(12, 'Seminar B', ImportRowException::MEMBER_NOT_FOUND, 'Anna Other')
        );

        $groups = ImportPresenter::groupProblems($rows);

        $this->assertSame(array('Anna Other', 'Erika Example'), array_column($groups['notFound'], 'name'));
        $this->assertSame(array(3, 9), array_column($groups['notFound'][1]['rows'], 'row'));
        $this->assertSame(array('Seminar A', 'Seminar B'), array_column($groups['notFound'][1]['rows'], 'title'));
        $this->assertSame(array(), $groups['other']);
    }

    public function testEachKindOfProblemHasItsOwnGroup(): void
    {
        $conflict = self::failed(2, 'Seminar A', ImportRowException::MEMBER_CONFLICT, '');
        $conflict['problem']['columns'] = array(array('column' => 'profile_number', 'value' => '1', 'member' => null));
        $rows = array(
            self::failed(1, 'Seminar A', ImportRowException::MEMBER_AMBIGUOUS, 'Dana Twofold'),
            $conflict,
            array('row' => 3, 'status' => 'error', 'title' => '', 'begin' => '', 'messages' => array('The row has no activity title.')),
            array('row' => 4, 'status' => 'error', 'title' => '', 'begin' => '', 'messages' => array('The row has no activity title.'))
        );

        $groups = ImportPresenter::groupProblems($rows);

        $this->assertSame(array('Dana Twofold'), array_column($groups['ambiguous'], 'name'));
        $this->assertSame(array(2), array_column($groups['conflicts'], 'row'));
        $this->assertCount(1, $groups['other']);
        $this->assertSame(array(3, 4), array_column($groups['other'][0]['rows'], 'row'));
    }

    /**
     * A row that failed on its member, as ImportService reports it.
     *
     * @return array<string,mixed>
     */
    private static function failed(int $number, string $title, string $kind, string $name): array
    {
        return array(
            'row' => $number,
            'status' => 'error',
            'title' => $title,
            'begin' => '2026-03-01',
            'messages' => array('No member is called "' . $name . '".'),
            'problem' => array('kind' => $kind, 'name' => $name, 'suggestions' => array(), 'candidates' => array())
        );
    }

    /**
     * A row that was imported.
     *
     * @return array<string,mixed>
     */
    private static function ok(int $number): array
    {
        return array('row' => $number, 'status' => 'create', 'title' => 'Seminar', 'begin' => '2026-03-01', 'messages' => array());
    }
}
