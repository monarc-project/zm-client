<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Scenario\Table;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityNotFoundException;
use Monarc\Core\Entity\AssetSuperClass;
use Monarc\FrontOffice\Entity\Anr;
use Monarc\FrontOffice\Entity\Instance;
use Monarc\FrontOffice\Entity\InstanceRisk;
use Monarc\FrontOffice\Entity\InstanceRiskOp;

/** Reads a bounded source projection in one read-only, repeatable-read transaction; never flushes ORM changes. */
final class MigrationPreviewSourceTable
{
    public const MAX_ASSETS = 2000;
    public const MAX_RISKS = 10000;

    public function __construct(private EntityManager $entityManager)
    {
    }

    public function readSource(int $anrId, int $userId): array
    {
        $db = $this->entityManager->getConnection();
        if ($db->isTransactionActive()) {
            throw new \RuntimeException('A source extraction requires its own read-only transaction.');
        }
        $db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->executeStatement('SET TRANSACTION READ ONLY');
        $db->beginTransaction();
        try {
            $source = $db->fetchAssociative(
                'SELECT id, uuid, label, language, language_code, seuil1, seuil2, seuil_rolf1, seuil_rolf2 '
                . "FROM anrs WHERE id = ? AND analysis_type = 'asset' AND status = 1 "
                . 'AND EXISTS (SELECT 1 FROM users_anrs ua WHERE ua.anr_id = anrs.id AND ua.user_id = ?) '
                . 'AND NOT EXISTS (SELECT 1 FROM snapshots s WHERE s.anr_id = anrs.id)',
                [$anrId, $userId]
            );
            if (!$source || !in_array((int)$source['language'], [1, 2, 3, 4], true)) {
                throw new \OutOfRangeException('The source analysis is not available for this preview.');
            }
            $assetCount = (int)$db->fetchOne('SELECT COUNT(*) FROM instances WHERE anr_id = ?', [$anrId]);
            $riskCount = (int)$db->fetchOne('SELECT COUNT(*) FROM instances_risks WHERE anr_id = ?', [$anrId])
                + (int)$db->fetchOne('SELECT COUNT(*) FROM instances_risks_op WHERE anr_id = ?', [$anrId]);
            if ($assetCount > self::MAX_ASSETS || $riskCount > self::MAX_RISKS) {
                throw new \OutOfRangeException('This preview supports up to 2000 asset instances and 10000 source risks.');
            }
            $index = (int)$source['language'];
            $nodes = [];
            $risks = [];
            foreach ($this->entityManager->getRepository(Instance::class)->findBy(['anr' => $anrId], ['id' => 'ASC']) as $instance) {
                $key = 'instance:' . $instance->getId();
                $object = $this->reference($this->read(fn () => $instance->getObject()), $anrId);
                $name = $instance->getName($index) ?: $instance->getLabel($index)
                    ?: ($object?->getName($index) ?: $object?->getLabel($index)) ?: $key;
                $asset = $this->reference($this->read(fn () => $instance->getAsset()), $anrId);
                $parent = $this->read(fn () => $instance->getParent());
                $riskKeys = [];
                foreach ([...$instance->getInstanceRisks(), ...$instance->getOperationalInstanceRisks()] as $risk) {
                    if ((int)$risk->getAnr()->getId() !== $anrId || (int)$risk->getInstance()->getId() !== (int)$instance->getId()) {
                        throw new \RuntimeException('Invalid source risk membership.');
                    }
                    $projected = $this->risk($risk, $source, $name, $key);
                    $riskKeys[] = $projected['key'];
                    $risks[] = $projected;
                }
                sort($riskKeys, SORT_STRING);
                $nodes[$key] = [
                    'key' => $key, 'label' => $name,
                    'kind' => $asset && $asset->getType() === AssetSuperClass::TYPE_PRIMARY ? 'primary' : 'secondary',
                    'parent' => $parent ? 'instance:' . $parent->getId() : null,
                    'riskKeys' => $riskKeys, 'children' => [],
                ];
            }
            // An orphan/cycle is a source-data error, never permission to widen the scope.
            $assets = [];
            $build = function (string $key, array $ancestors = []) use (&$build, $nodes): array {
                if (isset($ancestors[$key]) || count($ancestors) >= 64) {
                    throw new \OutOfRangeException('The source asset hierarchy contains a cycle.');
                }
                $ancestors[$key] = true;
                $node = $nodes[$key];
                unset($node['parent']);
                foreach ($nodes as $childKey => $child) {
                    if ($child['parent'] === $key) {
                        $node['children'][] = $build($childKey, $ancestors);
                    }
                }

                return $node;
            };
            foreach ($nodes as $key => $node) {
                if ($node['parent'] !== null && !isset($nodes[$node['parent']])) {
                    throw new \OutOfRangeException('A source asset parent is unavailable.');
                }
                // Check the parent chain even for cycles disconnected from all roots.
                $seen = [];
                $cursor = $key;
                $path = [];
                while ($cursor !== null) {
                    if (isset($seen[$cursor]) || count($seen) >= 64) {
                        throw new \OutOfRangeException('The source asset hierarchy contains a cycle.');
                    }
                    $seen[$cursor] = true;
                    array_unshift($path, $nodes[$cursor]['label']);
                    $cursor = $nodes[$cursor]['parent'];
                }
                foreach ($risks as &$risk) {
                    if ($risk['instanceKey'] === $key) {
                        $risk['assetPath'] = implode(' / ', $path);
                        $risk['branch'] = $path[0];
                    }
                }
                unset($risk);
                if ($node['parent'] === null) {
                    $assets[] = $build($key);
                }
            }
            usort($risks, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
            $criteria = [];
            foreach (['scales', 'scales_comments', 'scales_impact_types', 'operational_risks_scales',
                'operational_risks_scales_comments', 'operational_risks_scales_types'] as $table) {
                $rows = $db->fetchAllAssociative("SELECT * FROM $table WHERE anr_id = ? ORDER BY id LIMIT 2001", [$anrId]);
                if (count($rows) > 2000) {
                    throw new \OutOfRangeException('The source criteria exceed the preview extraction limit.');
                }
                $criteria[$table] = array_map(static function (array $row) use ($index): array {
                    $item = array_intersect_key($row, array_flip([
                        'id', 'type', 'min', 'max', 'value', 'scale_value', 'scale_id', 'scale_type_id',
                        'operational_risk_scale_id', 'operational_risk_scale_type_id', 'is_hidden',
                    ]));
                    foreach (['label', 'description', 'comment'] as $field) {
                        if (isset($row[$field . $index]) || isset($row[$field])) {
                            $item[$field] = (string)($row[$field . $index] ?? $row[$field]);
                        }
                    }

                    return $item;
                }, $rows);
            }
            $result = [
                'schemaVersion' => 1, 'key' => (string)$source['uuid'], 'title' => (string)$source['label'],
                'languageCode' => (string)$source['language_code'], 'assets' => $assets, 'risks' => $risks,
                'groups' => [], 'legacyCriteria' => $criteria,
            ];
            $db->commit();

            return $result;
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    private function risk(InstanceRisk|InstanceRiskOp $risk, array $source, string $name, string $instanceKey): array
    {
        $anrId = (int)$source['id'];
        $index = (int)$source['language'];
        $operational = $risk instanceof InstanceRiskOp;
        $kind = $operational ? 'operational' : 'information';
        $definition = $this->reference($this->read(fn () => $operational ? $risk->getRolfRisk() : $risk->getAmv()), $anrId);
        $threat = $operational ? null : $this->reference($this->read(fn () => $risk->getThreat()), $anrId);
        $vulnerability = $operational ? null : $this->reference($this->read(fn () => $risk->getVulnerability()), $anrId);
        $riskSource = $this->reference($this->read(fn () => $risk->getRiskSource()), $anrId);
        $label = $riskSource ? $riskSource->getLabel() : '';
        $translated = json_decode($label, true);
        if (is_array($translated)) {
            $label = (string)($translated[$source['language_code']] ?? '');
        }
        $controls = [];
        foreach ($definition ? $definition->getMeasures() : [] as $measure) {
            if ($this->reference($measure, $anrId) !== null) {
                $controls[] = ['key' => 'control:' . $measure->getUuid(),
                    'label' => $measure->getLabel($index), 'implementation' => 'unverified'];
            }
        }
        usort($controls, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
        $recommendations = [];
        foreach ($risk->getRecommendationRisks() as $link) {
            $recommendation = $this->reference($this->read(fn () => $link->getRecommendation()), $anrId);
            if ($recommendation) {
                $recommendations[] = ['key' => 'recommendation:' . $recommendation->getUuid(),
                    'label' => $recommendation->getDescription()];
            }
        }
        usort($recommendations, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
        $owner = $this->reference($this->read(fn () => $risk->getRiskOwnerSupervisor()), $anrId);
        $score = $operational ? $risk->getCacheNetRisk() : $risk->getCacheMaxRisk();
        $inputs = $operational ? [
            'netLikelihood' => $risk->getNetProb(), 'grossLikelihood' => $risk->getBrutProb(),
            'targetLikelihood' => $risk->getTargetedProb(), 'grossScore' => $risk->getCacheBrutRisk(),
            'targetScore' => $risk->getCacheTargetedRisk(),
        ] : [
            'threatRate' => $risk->getThreatRate(), 'vulnerabilityRate' => $risk->getVulnerabilityRate(),
            'confidentialityRisk' => $risk->getRiskConfidentiality(), 'integrityRisk' => $risk->getRiskIntegrity(),
            'availabilityRisk' => $risk->getRiskAvailability(), 'targetScore' => $risk->getCacheTargetedRisk(),
        ];
        if ($operational) {
            $inputs['dimensions'] = [];
            foreach ($risk->getOperationalInstanceRiskScales() as $scale) {
                $inputs['dimensions'][] = ['key' => (string)$scale->getOperationalRiskScaleType()->getId(),
                    'net' => $scale->getNetValue(), 'gross' => $scale->getBrutValue(), 'target' => $scale->getTargetedValue()];
            }
            usort($inputs['dimensions'], static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
        }
        $inputs['kindOfMeasure'] = $risk->getKindOfMeasure();
        $inputs['comment'] = $risk->getComment();
        $inputs['mitigation'] = $operational ? $risk->getMitigation() : $risk->getCommentAfter();
        $title = $operational ? $risk->getRiskCacheLabel($index)
            : implode(' / ', array_filter([$threat?->getLabel($index), $vulnerability?->getLabel($index)]));

        return [
            'key' => $kind . ':' . $risk->getId(), 'instanceKey' => $instanceKey, 'kind' => $kind,
            'title' => $title ?: $name, 'branch' => '', 'assetPath' => '',
            'narrative' => $risk->getContext() ?: ($operational ? $risk->getRiskCacheDescription($index) : ''),
            'owner' => $owner?->getName(), 'riskSource' => $label, 'cause' => '',
            'threat' => $threat?->getLabel($index) ?? '', 'vulnerability' => $vulnerability?->getLabel($index) ?? '',
            'event' => '', 'consequence' => '',
            'subjects' => [['key' => $instanceKey, 'label' => $name, 'kind' => 'asset']],
            'controls' => $controls, 'recommendations' => $recommendations,
            'warnings' => ['source_narrative_review_required', ...($controls ? ['unverified_controls'] : [])],
            'legacy' => ['score' => $score >= 0 ? $score : null, 'evaluated' => $score >= 0,
                'scale' => $operational ? 'Operational source criteria' : 'AMV source criteria',
                'thresholds' => ($operational ? $source['seuil_rolf1'] : $source['seuil1']) . ' / '
                    . ($operational ? $source['seuil_rolf2'] : $source['seuil2']), 'inputs' => $inputs],
        ];
    }

    private function reference(mixed $entity, int $anrId): mixed
    {
        return is_object($entity) && method_exists($entity, 'getAnr')
            && $this->read(fn () => (int)$entity->getAnr()->getId()) === $anrId ? $entity : null;
    }

    private function read(callable $read): mixed
    {
        try {
            return $read();
        } catch (EntityNotFoundException|\Error) {
            return null;
        }
    }
}
