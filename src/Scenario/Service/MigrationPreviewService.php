<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Scenario\Service;

use Monarc\Core\Exception\ActionForbiddenException;
use Monarc\Core\Scenario\Feature\ScenarioCapability;
use Monarc\Core\Service\ConnectedUserService;
use Monarc\FrontOffice\Entity\Anr;
use Monarc\FrontOffice\Entity\User;
use Monarc\FrontOffice\Scenario\Table\MigrationPreviewSourceTable;

/** Revalidates source authority and builds deterministic, review-only proposals; writes no application records. */
final class MigrationPreviewService
{
    public const RULE_VERSION = 'asset-evidence-v1';
    public const MAX_PROPOSAL_RISKS = 200;

    public function __construct(
        private MigrationPreviewSourceTable $sources,
        private ScenarioLaunchAccessService $access,
        private ScenarioCapability $capability,
        private ConnectedUserService $users
    ) {
    }

    public function source(Anr $anr): array
    {
        return self::inventory($this->snapshot($anr));
    }

    public function proposal(Anr $anr, array $request): array
    {
        $snapshot = $this->snapshot($anr);
        if (!hash_equals($snapshot['fingerprint'], $request['fingerprint'])) {
            throw new \DomainException('The source has changed. Refresh the source and review your mappings.');
        }
        $selected = self::select($snapshot, $request['scope']);
        if (count($selected) > self::MAX_PROPOSAL_RISKS) {
            throw new \OutOfRangeException('Select a smaller asset scope: a proposal supports up to 200 source risks.');
        }
        $snapshot['risks'] = $selected;
        $snapshot['projection'] = 'selection';

        return ['source' => $snapshot, 'mappingRuleVersion' => self::RULE_VERSION,
            'candidates' => array_map([self::class, 'candidate'], $selected)];
    }

    private function snapshot(Anr $anr): array
    {
        $user = $this->users->getConnectedUser();
        if (!$this->capability->isEnabled() || !$user instanceof User
            || !$this->access->canPreviewMigration($user, (int)$anr->getId())) {
            throw new ActionForbiddenException('Full source analysis read access is required for migration preview.');
        }
        $payload = $this->sources->readSource((int)$anr->getId(), (int)$user->getId());
        $payload['mappingRuleVersion'] = self::RULE_VERSION;
        $payload['fingerprint'] = self::fingerprint($payload);
        $payload['capturedAt'] = gmdate('Y-m-d\TH:i:s\Z');
        $payload['limits'] = ['assets' => MigrationPreviewSourceTable::MAX_ASSETS,
            'sourceRisks' => MigrationPreviewSourceTable::MAX_RISKS, 'proposalRisks' => self::MAX_PROPOSAL_RISKS];

        return $payload;
    }

    public static function fingerprint(array $snapshot): string
    {
        unset($snapshot['capturedAt'], $snapshot['fingerprint'], $snapshot['limits'], $snapshot['projection']);
        $normalize = function (mixed $value) use (&$normalize): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            } elseif ($value !== [] && is_array($value[0]) && isset($value[0]['key'])) {
                usort($value, static fn (array $a, array $b): int => strcmp((string)$a['key'], (string)$b['key']));
            }

            return array_map($normalize, $value);
        };

        return hash('sha256', json_encode($normalize($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Inventory contains bounded scope metadata only; no owner, narrative, control or recommendation evidence. */
    public static function inventory(array $snapshot): array
    {
        unset($snapshot['legacyCriteria']);
        $snapshot['projection'] = 'inventory';
        $snapshot['risks'] = array_map(static function (array $risk): array {
            return array_intersect_key($risk, array_flip(['key', 'kind', 'title', 'branch', 'assetPath'])) + [
                'narrative' => '', 'owner' => null, 'riskSource' => '', 'cause' => '', 'threat' => '', 'vulnerability' => '',
                'event' => '', 'consequence' => '', 'subjects' => [], 'controls' => [], 'recommendations' => [],
                'warnings' => [], 'legacy' => ['score' => null, 'scale' => '', 'thresholds' => '',
                    'evaluated' => (bool)$risk['legacy']['evaluated']],
            ];
        }, $snapshot['risks']);

        return $snapshot;
    }

    public static function select(array $snapshot, array $scope): array
    {
        $assetKeys = [];
        $visit = function (array $assets) use (&$visit, &$assetKeys): void {
            foreach ($assets as $asset) {
                $assetKeys[] = $asset['key'];
                $visit($asset['children']);
            }
        };
        $visit($snapshot['assets']);
        $riskKeys = array_column($snapshot['risks'], 'key');
        if (array_diff($scope['assetKeys'], $assetKeys) || array_diff($scope['excludedRiskKeys'], $riskKeys)) {
            throw new \InvalidArgumentException('The selected scope contains unavailable source references.');
        }
        $included = [];
        $includeBranch = function (array $assets) use (&$includeBranch, &$included, $scope): void {
            foreach ($assets as $asset) {
                $selected = in_array($asset['key'], $scope['assetKeys'], true);
                if ($selected) {
                    $included = array_merge($included, $asset['riskKeys']);
                }
                // Scope keys from the UI represent direct memberships. A primary key may be
                // selected while a child was explicitly deselected, so expansion stays client-explicit.
                $includeBranch($asset['children']);
            }
        };
        $includeBranch($snapshot['assets']);
        $selected = array_values(array_filter($snapshot['risks'], static fn (array $risk): bool =>
            in_array($risk['key'], $included, true) && !in_array($risk['key'], $scope['excludedRiskKeys'], true)
            && ($scope['kind'] === 'all' || $risk['kind'] === $scope['kind'])
            && ($scope['evaluation'] === 'all'
                || ($scope['evaluation'] === 'evaluated') === (bool)$risk['legacy']['evaluated'])));
        usort($selected, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));

        return $selected;
    }

    public static function candidate(array $risk): array
    {
        return ['key' => $risk['key'], 'members' => [$risk], 'fields' => [
            'title' => $risk['title'], 'riskSource' => $risk['riskSource'], 'cause' => $risk['cause'],
            'threat' => $risk['threat'], 'vulnerability' => $risk['vulnerability'], 'event' => $risk['event'],
            'consequence' => $risk['consequence'], 'proposedOwner' => '',
            'subjectKeys' => array_column($risk['subjects'], 'key'),
            // A source measure association proves neither implementation nor effectiveness.
            'controlKeys' => [],
        ], 'provenance' => ['sourceRiskKey' => $risk['key'], 'mappingRuleVersion' => self::RULE_VERSION],
            'uncertainty' => 'business_narrative_review_required'];
    }
}
