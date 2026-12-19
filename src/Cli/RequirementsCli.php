<?php
namespace AdmidioPlugin\Requirements\Cli;

use Admidio\Components\Entity\Component;
use Admidio\Infrastructure\Cli\CliApplication;
use Admidio\Infrastructure\Exception;
use AdmidioPlugin\Requirements\Database\RequirementsTables;
use AdmidioPlugin\Requirements\Entity\Activity;
use AdmidioPlugin\Requirements\Entity\ActivityCredit;
use AdmidioPlugin\Requirements\Entity\ActivityFile;
use AdmidioPlugin\Requirements\Entity\Provider;
use AdmidioPlugin\Requirements\Entity\RequirementRoleRule;
use AdmidioPlugin\Requirements\Entity\RequirementType;
use AdmidioPlugin\Requirements\Service\ActivityService;
use AdmidioPlugin\Requirements\Service\ReviewService;
use AdmidioPlugin\Requirements\Service\ActivityFileService;
use AdmidioPlugin\Requirements\Service\FulfilmentService;
use AdmidioPlugin\Requirements\Service\ImportService;
use AdmidioPlugin\Requirements\Service\ProviderService;
use AdmidioPlugin\Requirements\Service\RequirementTypeService;
use AdmidioPlugin\Requirements\RequirementsPlugin;
use InvalidArgumentException;
use Throwable;

final class RequirementsCli
{
    /**
     * The visibility rule lives in ProviderService::findVisible(), which answers it through
     * Component::isAdministrable() - the requirements right rather than the generic administrator
     * flag - and is the same query the web list uses. The id, not the UUID: it is what
     * provider-update and provider-delete take, and a table of 36-character UUIDs is unreadable.
     */
    public static function providerList(array $arguments, array $options): int
    {
        global $gDb;

        $rows = array();
        foreach ((new ProviderService($gDb))->findVisible(CliApplication::optionString($options, 'query', '')) as $provider) {
            $rows[] = array(
                'id' => (int)$provider['rqp_id'],
                'name' => $provider['rqp_name'],
                'short_name' => $provider['rqp_short_name'],
                'public' => (bool)$provider['rqp_public'],
                'qualified' => (bool)$provider['rqp_qualified']
            );
        }

        CliApplication::writeRows(
            $rows,
            CliApplication::optionString($options, 'format', 'table'),
            $options
        );
        return 0;
    }

    public static function providerAdd(array $arguments, array $options): int
    {
        global $gDb;

        $provider = new Provider($gDb);
        $values = array(
            'rqp_name' => CliApplication::requireArgument($arguments, 0, 'name')
        );
        self::copyStringOption($options, 'short-name', $values, 'rqp_short_name');
        self::copyStringOption($options, 'address', $values, 'rqp_address');
        self::copyStringOption($options, 'url', $values, 'rqp_url');
        self::copyStringOption($options, 'description', $values, 'rqp_description');
        self::copyBoolOption($options, 'public', $values, 'rqp_public');
        self::copyBoolOption($options, 'qualified', $values, 'rqp_qualified');

        return self::mutate($options, function () use ($gDb, $provider, $values): array {
            (new ProviderService($gDb))->save($provider, $values);
            return self::providerRow($provider);
        });
    }

    public static function providerUpdate(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $provider = new Provider($gDb, self::resolvePluginId(
            RequirementsTables::providers(),
            'rqp_id',
            'rqp_uuid',
            CliApplication::requireArgument($arguments, 0, 'provider'),
            'Provider',
            'rqp_org_id = ?',
            array((int)$gCurrentOrgId)
        ));
        $values = array();
        self::copyStringOption($options, 'name', $values, 'rqp_name');
        self::copyStringOption($options, 'short-name', $values, 'rqp_short_name');
        self::copyStringOption($options, 'address', $values, 'rqp_address');
        self::copyStringOption($options, 'url', $values, 'rqp_url');
        self::copyStringOption($options, 'description', $values, 'rqp_description');
        self::copyBoolOption($options, 'public', $values, 'rqp_public');
        self::copyBoolOption($options, 'qualified', $values, 'rqp_qualified');

        return self::mutate($options, function () use ($gDb, $provider, $values): array {
            (new ProviderService($gDb))->save($provider, $values);
            return self::providerRow($provider);
        });
    }

    public static function providerDelete(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $provider = new Provider($gDb, self::resolvePluginId(
            RequirementsTables::providers(),
            'rqp_id',
            'rqp_uuid',
            CliApplication::requireArgument($arguments, 0, 'provider'),
            'Provider',
            'rqp_org_id = ?',
            array((int)$gCurrentOrgId)
        ));
        CliApplication::confirm('Delete provider "' . $provider->getValue('rqp_name') . '"?', $options);

        return self::mutate($options, function () use ($gDb, $provider): array {
            $row = self::providerRow($provider);
            (new ProviderService($gDb))->delete($provider);
            $row['deleted'] = true;
            return $row;
        });
    }

    public static function requirementList(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $rows = $gDb->queryPrepared(
            'SELECT rqt_id AS id, rqt_name AS name, rqt_short_name AS short_name,
                    rqt_period_unit AS period_unit, rqt_period_count AS period_count,
                    rqt_period_anchor AS period_anchor, rqt_multiple_roles_mode AS multiple_roles,
                    rqt_active AS active
               FROM ' . RequirementsTables::requirementTypes() . '
              WHERE rqt_org_id = ?
                AND rqt_usr_id IS NULL
              ORDER BY rqt_sequence, rqt_name',
            array((int)$gCurrentOrgId)
        )->fetchAll();

        CliApplication::writeRows($rows, CliApplication::optionString($options, 'format', 'table'), $options);
        return 0;
    }

    public static function requirementAdd(array $arguments, array $options): int
    {
        global $gDb;

        $type = new RequirementType($gDb);
        $values = self::requirementValues($options);
        $values['rqt_name'] = CliApplication::requireArgument($arguments, 0, 'name');

        return self::mutate($options, function () use ($gDb, $type, $values): array {
            (new RequirementTypeService($gDb))->saveType($type, $values);
            return self::requirementRow($type);
        });
    }

    public static function requirementUpdate(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $type = new RequirementType($gDb, self::resolvePluginId(
            RequirementsTables::requirementTypes(),
            'rqt_id',
            'rqt_uuid',
            CliApplication::requireArgument($arguments, 0, 'requirement'),
            'Requirement',
            'rqt_org_id = ? AND rqt_usr_id IS NULL',
            array((int)$gCurrentOrgId)
        ));
        $values = self::requirementValues($options);

        return self::mutate($options, function () use ($gDb, $type, $values): array {
            (new RequirementTypeService($gDb))->saveType($type, $values);
            return self::requirementRow($type);
        });
    }

    public static function requirementDelete(array $arguments, array $options): int
    {
        global $gDb;

        $type = self::loadRequirement(CliApplication::requireArgument($arguments, 0, 'requirement'));
        CliApplication::confirm(
            'Delete requirement "' . $type->getValue('rqt_name') . '" and all its role rules?',
            $options
        );

        return self::mutate($options, function () use ($gDb, $type): array {
            $row = self::requirementRow($type);
            (new RequirementTypeService($gDb))->deleteType($type);
            $row['deleted'] = true;
            return $row;
        });
    }

    public static function ruleList(array $arguments, array $options): int
    {
        global $gDb;

        $requirementTypeId = array_key_exists('requirement', $options)
            ? (int) self::loadRequirement(CliApplication::optionString($options, 'requirement'))
                ->getValue('rqt_id')
            : null;

        $rows = array();
        foreach ((new RequirementTypeService($gDb))->findRules($requirementTypeId) as $rule) {
            $rows[] = array(
                'id' => (int) $rule['rrr_id'],
                'requirement' => $rule['requirement_name'],
                'role' => $rule['role_name'],
                'required_credits' => $rule['rrr_required_credits'],
                'partial_mode' => $rule['rrr_partial_period_mode'],
                'proration_basis' => $rule['rrr_proration_basis'],
                'period_start_membership' => (bool) $rule['rrr_membership_at_period_start'],
                'valid_from' => $rule['rrr_valid_from'],
                'valid_until' => $rule['rrr_valid_until']
            );
        }

        CliApplication::writeRows($rows, CliApplication::optionString($options, 'format', 'table'), $options);
        return 0;
    }

    public static function ruleAdd(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $type = self::loadRequirement(CliApplication::requireArgument($arguments, 0, 'requirement'));
        $rule = new RequirementRoleRule($gDb);
        $values = self::ruleValues($options);
        $values['rrr_role_id'] = (int)CliApplication::requireArgument($arguments, 1, 'role');
        $values['rrr_required_credits'] = (float)CliApplication::requireArgument($arguments, 2, 'credits');

        return self::mutate($options, function () use ($gDb, $rule, $type, $values): array {
            (new RequirementTypeService($gDb))->saveRule($rule, $type, $values);
            return self::ruleRow($rule);
        });
    }

    public static function ruleUpdate(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $rule = new RequirementRoleRule($gDb, self::resolvePluginId(
            RequirementsTables::requirementRoleRules(),
            'rrr_id',
            'rrr_uuid',
            CliApplication::requireArgument($arguments, 0, 'rule'),
            'Requirement rule'
        ));
        $type = new RequirementType($gDb, (int)$rule->getValue('rrr_requirement_type_id'));
        if ((int)$type->getValue('rqt_org_id') !== (int)$gCurrentOrgId) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $values = self::ruleValues($options);
        self::copyIntOption($options, 'role', $values, 'rrr_role_id');
        self::copyFloatOption($options, 'credits', $values, 'rrr_required_credits');

        return self::mutate($options, function () use ($gDb, $rule, $type, $values): array {
            (new RequirementTypeService($gDb))->saveRule($rule, $type, $values);
            return self::ruleRow($rule);
        });
    }

    public static function ruleDelete(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $rule = new RequirementRoleRule($gDb, self::resolvePluginId(
            RequirementsTables::requirementRoleRules(),
            'rrr_id',
            'rrr_uuid',
            CliApplication::requireArgument($arguments, 0, 'rule'),
            'Requirement rule'
        ));
        $type = new RequirementType($gDb, (int)$rule->getValue('rrr_requirement_type_id'));
        if ((int)$type->getValue('rqt_org_id') !== (int)$gCurrentOrgId) {
            throw new Exception('SYS_NO_RIGHTS');
        }
        CliApplication::confirm(
            'Delete the ' . $type->getValue('rqt_name') . ' rule for role '
            . $rule->getValue('rrr_role_id') . '?',
            $options
        );

        return self::mutate($options, function () use ($gDb, $rule): array {
            $row = self::ruleRow($rule);
            (new RequirementTypeService($gDb))->deleteRule($rule);
            $row['deleted'] = true;
            return $row;
        });
    }

    public static function activityAdd(array $arguments, array $options): int
    {
        global $gDb, $gCurrentUser;

        $activity = new Activity($gDb);
        $values = self::activityValues($options);
        $values['rqa_title'] = CliApplication::requireArgument($arguments, 0, 'title');
        $values['rqa_begin_date'] = CliApplication::optionString($options, 'begin');

        $user = array_key_exists('user', $options)
            ? CliApplication::resolveUser(CliApplication::optionString($options, 'user'))
            : $gCurrentUser;

        return self::mutate($options, function () use ($gDb, $activity, $values, $user): array {
            (new ActivityService($gDb))->save($activity, $values, (int)$user->getValue('usr_id'));
            return self::activityRow($activity);
        });
    }

    public static function activityUpdate(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $activity = new Activity($gDb, self::resolvePluginId(
            RequirementsTables::activities(),
            'rqa_id',
            'rqa_uuid',
            CliApplication::requireArgument($arguments, 0, 'activity'),
            'Activity',
            'rqa_org_id = ?',
            array((int)$gCurrentOrgId)
        ));
        $values = self::activityValues($options);

        return self::mutate($options, function () use ($gDb, $activity, $values): array {
            (new ActivityService($gDb))->save($activity, $values);
            return self::activityRow($activity);
        });
    }

    public static function activityList(array $arguments, array $options): int
    {
        global $gDb, $gCurrentUser;

        $userId = null;
        if (array_key_exists('user', $options)) {
            $user = CliApplication::resolveUser(CliApplication::optionString($options, 'user'));
            $userId = (int) $user->getValue('usr_id');
        }

        $type = array_key_exists('requirement', $options)
            ? self::loadRequirement(CliApplication::optionString($options, 'requirement'))
            : null;

        // findActivities() narrows a non-administrator to their own rows on its own, so an actor
        // asking for somebody else simply gets their own list rather than an error. Say so instead.
        if ($userId !== null
            && $userId !== (int) $gCurrentUser->getValue('usr_id')
            && !Component::isAdministrable(RequirementsPlugin::ID)) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $activities = (new ActivityService($gDb))->findActivities(
            $userId,
            CliApplication::optionString($options, 'query', ''),
            $type === null ? null : (int) $type->getValue('rqt_id')
        );

        $rows = array();
        foreach ($activities as $activity) {
            $row = array(
                'id' => (int) $activity['rqa_id'],
                'title' => $activity['rqa_title'],
                'member' => trim(($activity['first_name'] ?? '') . ' ' . ($activity['last_name'] ?? '')),
                'begin_date' => $activity['rqa_begin_date'],
                'end_date' => $activity['rqa_end_date'],
                'provider' => $activity['rqa_provider_short_name'] ?: $activity['rqa_provider_name'],
                'status' => $activity['rqa_status']
            );
            if ($type !== null) {
                $row['credited_period'] = $activity['rac_period_reference'];
                $row['claimed'] = $activity['rac_credits_claimed'];
                $row['accepted'] = $activity['rac_credits_accepted'];
                $row['review_status'] = $activity['rac_review_status'];
            }
            $rows[] = $row;
        }

        CliApplication::writeRows($rows, CliApplication::optionString($options, 'format', 'table'), $options);
        return 0;
    }

    /**
     * Submit an activity: a draft becomes submitted, and with --review its credits go to the
     * reviewers, as "Submit for review" does on the web.
     *
     * @param array<int,string> $arguments The activity as UUID or id.
     * @param array<string,mixed> $options --review, --message, --format and --dry-run.
     * @throws Exception
     */
    public static function activitySubmit(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $activity = new Activity($gDb, self::resolvePluginId(
            RequirementsTables::activities(),
            'rqa_id',
            'rqa_uuid',
            CliApplication::requireArgument($arguments, 0, 'activity'),
            'Activity',
            'rqa_org_id = ?',
            array((int)$gCurrentOrgId)
        ));

        $forReview = CliApplication::optionBool($options, 'review', false) === true;
        $message = CliApplication::optionString($options, 'message', '');

        return self::mutate($options, function () use ($gDb, $activity, $forReview, $message): array {
            if ($forReview) {
                // Moves a draft on as well, and opens the review for the configured reviewers.
                (new ReviewService($gDb))->submitActivity($activity, 0, 0, $message);
            } else {
                (new ActivityService($gDb))->submit($activity);
            }
            return self::activityRow($activity);
        });
    }

    public static function activityDelete(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $activity = new Activity($gDb, self::resolvePluginId(
            RequirementsTables::activities(),
            'rqa_id',
            'rqa_uuid',
            CliApplication::requireArgument($arguments, 0, 'activity'),
            'Activity',
            'rqa_org_id = ?',
            array((int)$gCurrentOrgId)
        ));
        CliApplication::confirm('Delete activity "' . $activity->getValue('rqa_title') . '"?', $options);

        return self::mutate($options, function () use ($gDb, $activity): array {
            $row = self::activityRow($activity);
            (new ActivityService($gDb))->delete($activity);
            $row['deleted'] = true;
            return $row;
        });
    }

    /**
     * Create or update one credit of an activity, and optionally record a reviewer's decision on it.
     *
     * @param array<int,string> $arguments Activity, requirement, credited period and claimed credits.
     * @param array<string,mixed> $options --accepted, --review-status, --review-comment, --format and --dry-run.
     * @throws Exception|InvalidArgumentException
     */
    public static function creditSet(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $activity = new Activity($gDb, self::resolvePluginId(
            RequirementsTables::activities(),
            'rqa_id',
            'rqa_uuid',
            CliApplication::requireArgument($arguments, 0, 'activity'),
            'Activity',
            'rqa_org_id = ?',
            array((int)$gCurrentOrgId)
        ));
        $type = self::loadRequirement(CliApplication::requireArgument($arguments, 1, 'requirement'));
        $period = CliApplication::requireArgument($arguments, 2, 'period');
        $claimed = (float)CliApplication::requireArgument($arguments, 3, 'claimed');
        $accepted = array_key_exists('accepted', $options)
            ? CliApplication::optionFloat($options, 'accepted') : null;
        $reviewStatus = CliApplication::optionString($options, 'review-status', '');
        $reviewComment = array_key_exists('review-comment', $options)
            ? CliApplication::optionString($options, 'review-comment', '') : null;

        $existingId = self::findCreditId(
            (int)$activity->getValue('rqa_id'),
            (int)$type->getValue('rqt_id'),
            FulfilmentService::normalizePeriodReference($type, $period)
        );
        $credit = new ActivityCredit($gDb, $existingId);

        return self::mutate($options, function () use (
            $gDb, $credit, $activity, $type, $period, $claimed, $accepted, $reviewStatus, $reviewComment
        ): array {
            $decides = $accepted !== null || $reviewStatus !== '' || $reviewComment !== null;
            // An unchanged claim is not saved again: saving re-checks it against the decision on its
            // parent, which a reviewer recording the decision on the part must not run into.
            $claimChanged = $credit->isNewRecord()
                || (float) $credit->getValue('rac_credits_claimed', 'database') !== $claimed;
            if ($claimChanged || !$decides) {
                (new ActivityService($gDb))->saveCredit($credit, $activity, $type, $period, $claimed);
            }
            // A decision is the reviewer's, so it goes through the review, with its permission check.
            if ($decides) {
                $creditId = (int) $credit->getValue('rac_id');
                $reviews = new ReviewService($gDb);
                if (!$reviews->mayDecideCredit($creditId)) {
                    throw new InvalidArgumentException(
                        'No decision can be recorded on this credit: it is not part of an open review that'
                        . ' you are a reviewer of. A credit is decided once its activity or period was'
                        . ' submitted for review, or at once in the review mode approval_queue.'
                    );
                }
                $stored = $credit->getValue('rac_credits_accepted', 'database');
                $reviews->saveDecisions(array($creditId => array(
                    'accepted' => $accepted ?? (($stored === null || $stored === '') ? null : (float) $stored),
                    'status' => $reviewStatus,
                    'comment' => $reviewComment ?? (string) $credit->getValue('rac_review_comment', 'database')
                )));
                $credit->readDataById($creditId);
            }
            return array(
                'uuid' => $credit->getValue('rac_uuid'),
                'activity' => $activity->getValue('rqa_uuid'),
                'requirement' => $type->getValue('rqt_name'),
                'period_reference' => $credit->getValue('rac_period_reference', 'database'),
                'claimed' => $credit->getValue('rac_credits_claimed'),
                'accepted' => $credit->getValue('rac_credits_accepted'),
                'review_status' => $credit->getValue('rac_review_status')
            );
        });
    }

    public static function creditDelete(array $arguments, array $options): int
    {
        global $gDb, $gCurrentOrgId;

        $activity = new Activity($gDb, self::resolvePluginId(
            RequirementsTables::activities(),
            'rqa_id',
            'rqa_uuid',
            CliApplication::requireArgument($arguments, 0, 'activity'),
            'Activity',
            'rqa_org_id = ?',
            array((int)$gCurrentOrgId)
        ));
        $type = self::loadRequirement(CliApplication::requireArgument($arguments, 1, 'requirement'));
        $period = FulfilmentService::normalizePeriodReference(
            $type,
            CliApplication::requireArgument($arguments, 2, 'period')
        );

        $creditId = self::findCreditId(
            (int)$activity->getValue('rqa_id'),
            (int)$type->getValue('rqt_id'),
            $period
        );
        if ($creditId === 0) {
            throw new InvalidArgumentException(
                'No credit exists for this activity, requirement and period (' . $period . ').'
            );
        }
        $credit = new ActivityCredit($gDb, $creditId);
        CliApplication::confirm(
            'Delete the ' . $type->getValue('rqt_name') . ' credit of "'
            . $activity->getValue('rqa_title') . '" for ' . $period . '?',
            $options
        );

        return self::mutate($options, function () use ($gDb, $credit, $activity, $type, $period): array {
            (new ActivityService($gDb))->deleteCredit($credit, $activity);
            return array(
                'activity' => $activity->getValue('rqa_uuid'),
                'requirement' => $type->getValue('rqt_name'),
                'period_reference' => $period,
                'deleted' => true
            );
        });
    }

    /**
     * Import activities and their credits from a CSV or spreadsheet file (§12).
     *
     * The command is the same three steps the wizard walks: read, analyse, write. Without
     * `--commit` it stops after the analysis and prints what an import would do, which is the
     * preview - and a preview here is not a rolled-back import but a pass that never writes, so a
     * `--dry-run` style rollback cannot take a surrounding transaction with it.
     *
     * @throws Exception|InvalidArgumentException
     */
    public static function import(array $arguments, array $options): int
    {
        global $gDb;

        $file = CliApplication::requireArgument($arguments, 0, 'file');
        $service = new ImportService($gDb);

        $rows = $service->readFile(
            $file,
            CliApplication::optionString($options, 'format-in', 'AUTO'),
            CliApplication::optionString($options, 'encoding', ''),
            CliApplication::optionString($options, 'delimiter', ''),
            CliApplication::optionString($options, 'enclosure', 'AUTO'),
            CliApplication::optionString($options, 'worksheet', '')
        );

        // --map is repeatable: --map=title=Course --map=credit_CPD=Points
        $assignments = array();
        foreach (CliApplication::optionValues($options, 'map') as $assignment) {
            $parts = explode('=', $assignment, 2);
            if (count($parts) !== 2 || trim($parts[0]) === '') {
                throw new InvalidArgumentException(
                    'The option --map expects FIELD=COLUMN, got "' . $assignment . '".'
                );
            }
            $assignments[trim($parts[0])] = trim($parts[1]);
        }

        $firstRowHeader = CliApplication::optionBool($options, 'no-header', false) !== true;
        $mapping = $service->resolveMapping(
            $rows,
            $assignments,
            $firstRowHeader,
            Component::isAdministrable(RequirementsPlugin::ID)
        );

        $importOptions = array(
            'firstRowHeader' => $firstRowHeader,
            'duplicates' => CliApplication::optionString($options, 'duplicates', ''),
            'tolerantNames' => CliApplication::optionBool($options, 'exact-names', false) !== true
        );
        if (array_key_exists('user', $options)) {
            $importOptions['userId'] = (int) CliApplication::resolveUser(
                CliApplication::optionString($options, 'user')
            )->getValue('usr_id');
        }

        $commit = CliApplication::optionBool($options, 'commit', false) === true;
        $result = $commit
            ? $service->import($rows, $mapping, $importOptions)
            : $service->analyse($rows, $mapping, $importOptions);

        $output = array();
        foreach ($result['rows'] as $row) {
            $credits = array();
            foreach ($row['credits'] as $credit) {
                $credits[] = $credit['requirement'] . ' ' . $credit['claimed'] . ' @ ' . $credit['period'];
            }

            $output[] = array(
                'row' => $row['row'],
                'status' => $row['status'],
                'member' => $row['member'],
                'title' => $row['title'],
                'begin' => $row['begin'],
                'credits' => implode(' | ', $credits),
                'messages' => implode(' | ', $row['messages'])
            );
        }

        // The counts go last so that they are the final line of a table and the caller of
        // --format=json still finds them under a key of their own.
        $output[] = array(
            'row' => null,
            'status' => $commit ? 'total' : 'preview',
            'member' => '',
            'title' => $result['summary']['rows'] . ' rows',
            'begin' => '',
            'credits' => $result['summary']['credits'] . ' credits',
            'messages' => ($commit ? 'imported ' : 'to create ') . $result['summary']['create']
                . ', updated ' . $result['summary']['update']
                . ', skipped ' . $result['summary']['skip']
                . ', errors ' . $result['summary']['error']
        );

        CliApplication::writeRows(
            $output,
            CliApplication::optionString($options, 'format', 'table'),
            $options
        );

        // A file that produced nothing but errors is a failed import, not a successful report of
        // failures - a script that pipes a nightly export in has to be able to notice.
        return $result['summary']['error'] > 0 && $result['summary']['create'] === 0 ? 1 : 0;
    }

    public static function report(array $arguments, array $options): int
    {
        global $gCurrentUser;

        // --requirement turns the report around: not every requirement of one member, but one
        // requirement across everybody it concerns. That is the roster the web review view shows,
        // and coverageForMembers() applies the administrator gate it needs.
        if (array_key_exists('requirement', $options)) {
            return self::rosterReport($options);
        }

        $user = array_key_exists('user', $options)
            ? CliApplication::resolveUser(CliApplication::optionString($options, 'user'))
            : $gCurrentUser;

        // The requirements right, not the generic administrator flag: the same question the rest of
        // the plugin asks, so a delegated administrator gets the same answer here as on the web.
        if ((int)$user->getValue('usr_id') !== (int)$gCurrentUser->getValue('usr_id')
            && !Component::isAdministrable(RequirementsPlugin::ID)) {
            throw new Exception('SYS_NO_RIGHTS');
        }
        if (!$user->isMemberOfOrganization()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $coverage = (new FulfilmentService($GLOBALS['gDb']))->coverageForUser(
            (int)$user->getValue('usr_id'),
            self::reportPeriod($options)
        );

        $rows = array();
        foreach ($coverage as $entry) {
            $rows[] = array(
                'requirement' => $entry['requirement'],
                'period' => $entry['period'],
                'attained' => $entry['attained'],
                'required' => $entry['required'],
                'coverage_percent' => $entry['coverage'],
                'status' => $entry['status'],
                'warnings' => implode(' | ', $entry['warnings'])
            );
            if (CliApplication::optionBool($options, 'details', false)) {
                foreach ($entry['activities'] as $activity) {
                    $rows[] = array(
                        'requirement' => '  ↳ ' . $activity['title'],
                        'period' => $activity['date'],
                        'attained' => $activity['effectiveCredits'],
                        'required' => null,
                        'coverage_percent' => null,
                        'status' => 'activity',
                        'warnings' => ''
                    );
                }
            }
        }

        CliApplication::writeRows(
            $rows,
            CliApplication::optionString($options, 'format', 'table'),
            $options
        );
        return 0;
    }

    /**
     * The administrative roster of one requirement: everybody it concerns in the requested period,
     * how far each of them has come, and with --details the contributions behind each number.
     *
     * The per-member report and this one print the same columns in the same order, so the same
     * downstream parser reads both; only the first column changes what it names.
     *
     * @throws Exception|InvalidArgumentException
     */
    private static function rosterReport(array $options): int
    {
        global $gDb;

        $type = self::loadRequirement(CliApplication::optionString($options, 'requirement'));
        $coverage = (new FulfilmentService($gDb))->coverageForMembers(
            (int) $type->getValue('rqt_id'),
            self::reportPeriod($options),
            CliApplication::optionString($options, 'status', '')
        );

        $rows = array();
        foreach ($coverage['members'] as $member) {
            $rows[] = array(
                'member' => $member['name'],
                'period' => $coverage['periodLabel'],
                'attained' => $member['attained'],
                'required' => $member['required'],
                'coverage_percent' => $member['percent'],
                'status' => $member['status'],
                'warnings' => implode(' | ', $member['warnings'])
            );

            if (CliApplication::optionBool($options, 'details', false)) {
                foreach ($member['contributions'] as $contribution) {
                    $rows[] = array(
                        'member' => '  ↳ ' . $contribution['title'],
                        'period' => $contribution['date'],
                        'attained' => $contribution['effectiveCredits'],
                        'required' => null,
                        'coverage_percent' => null,
                        'status' => 'activity',
                        'warnings' => ''
                    );
                }
            }
        }

        CliApplication::writeRows(
            $rows,
            CliApplication::optionString($options, 'format', 'table'),
            $options
        );
        return 0;
    }

    /**
     * The certificate files of one activity. The record check is the activity's own: a member sees
     * the evidence of their own activities and of nobody else's.
     *
     * @throws Exception|InvalidArgumentException
     */
    public static function fileList(array $arguments, array $options): int
    {
        global $gDb;

        $activity = self::loadActivity(CliApplication::requireArgument($arguments, 0, 'activity'));
        if (!$activity->isVisible()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $rows = array();
        foreach ((new ActivityFileService($gDb))->listForActivity((int) $activity->getValue('rqa_id')) as $file) {
            $rows[] = array(
                'uuid' => $file['raf_uuid'],
                'name' => $file['raf_name'],
                'mime_type' => $file['raf_mime_type'],
                'size' => (int) $file['raf_size']
            );
        }

        CliApplication::writeRows($rows, CliApplication::optionString($options, 'format', 'table'), $options);
        return 0;
    }

    /**
     * Attach a local file, for a migration or a batch of scanned certificates.
     *
     * The path is read rather than moved, and it goes through the same `add()` the web upload uses -
     * so the type is sniffed, and the size, count and quota limits apply exactly as they do there.
     *
     * @throws Exception|InvalidArgumentException
     */
    public static function fileAdd(array $arguments, array $options): int
    {
        global $gDb;

        $activity = self::loadActivity(CliApplication::requireArgument($arguments, 0, 'activity'));
        $path = CliApplication::requireArgument($arguments, 1, 'path');
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('The file "' . $path . '" is not readable.');
        }

        $upload = array(
            'name' => CliApplication::optionString($options, 'name', basename($path)),
            'tmp_name' => $path,
            'size' => (int) filesize($path),
            'error' => UPLOAD_ERR_OK
        );

        return self::mutate($options, function () use ($gDb, $activity, $upload): array {
            $file = (new ActivityFileService($gDb))->add($activity, $upload);

            return array(
                'uuid' => $file->getValue('raf_uuid'),
                'activity' => $activity->getValue('rqa_uuid'),
                'name' => $file->getValue('raf_name'),
                'mime_type' => $file->getValue('raf_mime_type'),
                'size' => (int) $file->getValue('raf_size')
            );
        });
    }

    /**
     * @throws Exception|InvalidArgumentException
     */
    public static function fileRemove(array $arguments, array $options): int
    {
        global $gDb;

        $file = new ActivityFile($gDb, self::resolvePluginId(
            RequirementsTables::activityFiles(),
            'raf_id',
            'raf_uuid',
            CliApplication::requireArgument($arguments, 0, 'file'),
            'File'
        ));
        if ((int) $file->getValue('raf_id') === 0) {
            throw new InvalidArgumentException('The file was not found.');
        }
        CliApplication::confirm('Delete the file "' . $file->getValue('raf_name') . '"?', $options);

        return self::mutate($options, function () use ($gDb, $file): array {
            $row = array(
                'uuid' => $file->getValue('raf_uuid'),
                'name' => $file->getValue('raf_name')
            );
            (new ActivityFileService($gDb))->delete($file);
            $row['deleted'] = true;
            return $row;
        });
    }

    /**
     * Reconcile the table with the disk.
     *
     * A file lives in two places, and an interrupted write leaves one of them behind. Neither kind
     * of debris is reachable through the UI, so nothing else would ever find it. The command
     * reports without changing anything unless `--commit` is given, for the same reason the import
     * does: a sweep that deletes by default is a bad first thing to run.
     *
     * @throws Exception|InvalidArgumentException
     */
    public static function filesGc(array $arguments, array $options): int
    {
        global $gDb;

        $commit = CliApplication::optionBool($options, 'commit', false) === true;
        $result = (new ActivityFileService($gDb))->collectGarbage(!$commit);

        $rows = array();
        foreach ($result['missingFiles'] as $uuid) {
            $rows[] = array(
                'kind' => 'row without file',
                'reference' => $uuid,
                'action' => $commit ? 'row deleted' : 'would delete the row'
            );
        }
        foreach ($result['orphanFiles'] as $name) {
            $rows[] = array(
                'kind' => 'file without row',
                'reference' => $name,
                'action' => $commit ? 'file deleted' : 'would delete the file'
            );
        }
        if ($rows === array()) {
            $rows[] = array('kind' => 'nothing to do', 'reference' => '', 'action' => '');
        }

        CliApplication::writeRows($rows, CliApplication::optionString($options, 'format', 'table'), $options);
        return 0;
    }

    /**
     * An activity of this organization, by UUID or id.
     *
     * @throws Exception|InvalidArgumentException
     */
    private static function loadActivity(string $reference): Activity
    {
        global $gDb, $gCurrentOrgId;

        return new Activity($gDb, self::resolvePluginId(
            RequirementsTables::activities(),
            'rqa_id',
            'rqa_uuid',
            $reference,
            'Activity',
            'rqa_org_id = ?',
            array((int) $gCurrentOrgId)
        ));
    }

    /**
     * The --period option as a Y-m-d date.
     *
     * A raw SYS_DATE_INVALID from deep inside the calculator does not say which option was wrong,
     * and --period=2026 is an easy thing to type.
     *
     * @throws InvalidArgumentException
     */
    private static function reportPeriod(array $options): string
    {
        $period = CliApplication::optionString($options, 'period', DATE_NOW);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $period);
        if ($parsed === false || $parsed->format('Y-m-d') !== $period) {
            throw new InvalidArgumentException(
                'The option --period expects a date as YYYY-MM-DD, got "' . $period . '".'
            );
        }

        return $period;
    }

    private static function mutate(array $options, callable $callback): int
    {
        global $gDb;

        $dryRun = CliApplication::optionBool($options, 'dry-run', false) ?? false;
        if ($dryRun) {
            $gDb->startTransaction();
        }

        try {
            $row = $callback();
            if ($dryRun) {
                $gDb->rollback();
                $row['dry_run'] = true;
            }
            CliApplication::writeRows(
                array($row),
                CliApplication::optionString($options, 'format', 'table'),
                $options
            );
            return 0;
        } catch (Throwable $exception) {
            if ($dryRun) {
                $gDb->rollback();
            }
            throw $exception;
        }
    }

    private static function loadRequirement(string $reference): RequirementType
    {
        global $gDb, $gCurrentOrgId;

        $id = self::resolvePluginId(
            RequirementsTables::requirementTypes(),
            'rqt_id',
            'rqt_uuid',
            $reference,
            'Requirement',
            'rqt_org_id = ? AND rqt_usr_id IS NULL',
            array((int)$gCurrentOrgId),
            'rqt_short_name'
        );
        return new RequirementType($gDb, $id);
    }

    private static function resolvePluginId(
        string $table,
        string $idColumn,
        string $uuidColumn,
        string $reference,
        string $label,
        string $additionalWhere = '',
        array $additionalParams = array(),
        ?string $shortNameColumn = null
    ): int {
        global $gDb;

        if (ctype_digit($reference)) {
            $where = $idColumn . ' = ?';
            $params = array((int)$reference);
        } else {
            $where = $uuidColumn . ' = ?';
            $params = array($reference);
            if ($shortNameColumn !== null) {
                $where = '(' . $where . ' OR ' . $shortNameColumn . ' = ?)';
                $params[] = $reference;
            }
        }
        if ($additionalWhere !== '') {
            $where .= ' AND (' . $additionalWhere . ')';
            $params = array_merge($params, $additionalParams);
        }

        $ids = array_values(array_unique(array_map(
            'intval',
            $gDb->queryPrepared(
                'SELECT ' . $idColumn . ' FROM ' . $table . ' WHERE ' . $where,
                $params
            )->fetchAll(\PDO::FETCH_COLUMN)
        )));
        if (count($ids) === 0) {
            throw new InvalidArgumentException($label . ' "' . $reference . '" was not found.');
        }
        if (count($ids) > 1) {
            throw new InvalidArgumentException($label . ' reference "' . $reference . '" is ambiguous.');
        }
        return $ids[0];
    }

    private static function findCreditId(int $activityId, int $typeId, string $periodReference): int
    {
        global $gDb;

        $ids = $gDb->queryPrepared(
            'SELECT rac_id
               FROM ' . RequirementsTables::activityCredits() . '
              WHERE rac_activity_id = ?
                AND rac_requirement_type_id = ?
                AND rac_period_reference = ?',
            array($activityId, $typeId, $periodReference)
        )->fetchAll(\PDO::FETCH_COLUMN);

        if (count($ids) > 1) {
            throw new InvalidArgumentException('Several credits exist for this activity, requirement and period.');
        }
        return isset($ids[0]) ? (int)$ids[0] : 0;
    }

    /*
     * The row helpers below read every date with the 'database' format. Without it Entity::getValue()
     * renders a date in the organization's display format, so `--format=json` would hand a machine
     * "01.01.2026" instead of "2026-01-01" - and the value could not be fed back into the command
     * that produced it.
     */

    private static function providerRow(Provider $provider): array
    {
        return array(
            'uuid' => $provider->getValue('rqp_uuid'),
            'name' => $provider->getValue('rqp_name'),
            'short_name' => $provider->getValue('rqp_short_name'),
            'public' => (bool)$provider->getValue('rqp_public'),
            'qualified' => (bool)$provider->getValue('rqp_qualified')
        );
    }

    /**
     * The output row of a requirement type.
     *
     * @param RequirementType $type The requirement to describe.
     * @return array<string,mixed>
     */
    private static function requirementRow(RequirementType $type): array
    {
        global $gDb;

        $parentId = (int) $type->getValue('rqt_parent_id');
        return array(
            'uuid' => $type->getValue('rqt_uuid'),
            'name' => $type->getValue('rqt_name'),
            'short_name' => $type->getValue('rqt_short_name'),
            'period_unit' => $type->getValue('rqt_period_unit'),
            'period_count' => $type->getValue('rqt_period_count'),
            'period_anchor' => $type->getValue('rqt_period_anchor'),
            'multiple_roles' => $type->getValue('rqt_multiple_roles_mode'),
            'parent' => $parentId > 0 ? (new RequirementType($gDb, $parentId))->getValue('rqt_uuid') : null,
            'review_mode' => $type->getValue('rqt_review_mode'),
            'review_due_days' => (int) $type->getValue('rqt_review_due_days'),
            'active' => (bool)$type->getValue('rqt_active')
        );
    }

    private static function ruleRow(RequirementRoleRule $rule): array
    {
        return array(
            'uuid' => $rule->getValue('rrr_uuid'),
            'requirement_id' => $rule->getValue('rrr_requirement_type_id'),
            'role_id' => $rule->getValue('rrr_role_id'),
            'required_credits' => $rule->getValue('rrr_required_credits'),
            'partial_mode' => $rule->getValue('rrr_partial_period_mode'),
            'period_start_membership' => (bool)$rule->getValue('rrr_membership_at_period_start'),
            'proration_basis' => $rule->getValue('rrr_proration_basis'),
            'valid_from' => $rule->getValue('rrr_valid_from', 'database'),
            'valid_until' => $rule->getValue('rrr_valid_until', 'database')
        );
    }

    private static function activityRow(Activity $activity): array
    {
        return array(
            'uuid' => $activity->getValue('rqa_uuid'),
            'user_id' => $activity->getValue('rqa_user_id'),
            'title' => $activity->getValue('rqa_title'),
            'begin_date' => $activity->getValue('rqa_begin_date', 'database'),
            'end_date' => $activity->getValue('rqa_end_date', 'database'),
            'certificate_date' => $activity->getValue('rqa_certificate_date', 'database'),
            'status' => $activity->getValue('rqa_status')
        );
    }

    /**
     * The fields of a requirement type the options of requirement-add and requirement-update set.
     *
     * @param array<string,mixed> $options The command options; only those given are returned.
     * @return array<string,mixed>
     * @throws Exception|InvalidArgumentException
     */
    private static function requirementValues(array $options): array
    {
        $values = array();
        self::copyStringOption($options, 'name', $values, 'rqt_name');
        self::copyStringOption($options, 'short-name', $values, 'rqt_short_name');
        self::copyStringOption($options, 'description', $values, 'rqt_description');
        self::copyStringOption($options, 'period-unit', $values, 'rqt_period_unit');
        self::copyIntOption($options, 'period-count', $values, 'rqt_period_count');
        self::copyStringOption($options, 'period-anchor', $values, 'rqt_period_anchor');
        self::copyStringOption($options, 'multiple-roles', $values, 'rqt_multiple_roles_mode');
        self::copyBoolOption($options, 'active', $values, 'rqt_active');
        self::copyIntOption($options, 'sequence', $values, 'rqt_sequence');
        self::copyStringOption($options, 'review-mode', $values, 'rqt_review_mode');
        self::copyIntOption($options, 'review-due-days', $values, 'rqt_review_due_days');
        if (array_key_exists('parent', $options)) {
            // An empty value makes the requirement a top-level one again.
            $parent = CliApplication::optionString($options, 'parent', '');
            $values['rqt_parent_id'] = $parent === '' ? 0 : (int) self::loadRequirement($parent)->getValue('rqt_id');
        }
        return $values;
    }

    private static function ruleValues(array $options): array
    {
        $values = array();
        self::copyStringOption($options, 'partial-mode', $values, 'rrr_partial_period_mode');
        self::copyBoolOption($options, 'member-at-period-start', $values, 'rrr_membership_at_period_start');
        self::copyStringOption($options, 'proration-basis', $values, 'rrr_proration_basis');
        self::copyStringOption($options, 'valid-from', $values, 'rrr_valid_from');
        self::copyStringOption($options, 'valid-until', $values, 'rrr_valid_until');
        return $values;
    }

    private static function activityValues(array $options): array
    {
        $map = array(
            'title' => 'rqa_title',
            'description' => 'rqa_description',
            'url' => 'rqa_url',
            'location' => 'rqa_location',
            'begin' => 'rqa_begin_date',
            'begin-time' => 'rqa_begin_time',
            'end' => 'rqa_end_date',
            'end-time' => 'rqa_end_time',
            'certificate' => 'rqa_certificate_date',
            'comments' => 'rqa_comments',
            'status' => 'rqa_status'
        );
        $values = array();
        foreach ($map as $option => $field) {
            self::copyStringOption($options, $option, $values, $field);
        }
        self::copyIntOption($options, 'provider', $values, 'rqa_provider_id');
        self::copyFloatOption($options, 'attendance', $values, 'rqa_attendance');
        return $values;
    }

    private static function copyStringOption(array $options, string $option, array &$values, string $field): void
    {
        if (array_key_exists($option, $options)) {
            $values[$field] = CliApplication::optionString($options, $option);
        }
    }

    private static function copyIntOption(array $options, string $option, array &$values, string $field): void
    {
        if (array_key_exists($option, $options)) {
            $values[$field] = CliApplication::optionInt($options, $option);
        }
    }

    private static function copyFloatOption(array $options, string $option, array &$values, string $field): void
    {
        if (array_key_exists($option, $options)) {
            $values[$field] = CliApplication::optionFloat($options, $option);
        }
    }

    private static function copyBoolOption(array $options, string $option, array &$values, string $field): void
    {
        if (array_key_exists($option, $options)) {
            $values[$field] = CliApplication::optionBool($options, $option);
        }
    }

    private function __construct()
    {
    }
}
