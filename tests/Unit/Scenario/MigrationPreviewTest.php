<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Tests\Unit\Scenario;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Monarc\FrontOffice\Entity\Anr;
use Monarc\FrontOffice\Entity\UserAnr;
use Monarc\FrontOffice\Scenario\Service\MigrationPreviewService as Preview;
use Monarc\FrontOffice\Scenario\Service\ScenarioLaunchAccessService as Access;
use Monarc\FrontOffice\Scenario\Table\LegacyBridgeTable;
use Monarc\FrontOffice\Scenario\Table\MigrationPreviewSourceTable;
use Monarc\FrontOffice\Scenario\Validator\MigrationPreviewRequestValidator as Validator;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Monarc\FrontOffice\Scenario\Service\MigrationPreviewService
 * @covers \Monarc\FrontOffice\Scenario\Service\ScenarioLaunchAccessService
 * @covers \Monarc\FrontOffice\Scenario\Table\MigrationPreviewSourceTable
 * @covers \Monarc\FrontOffice\Scenario\Table\LegacyBridgeTable
 * @covers \Monarc\FrontOffice\Scenario\Validator\MigrationPreviewRequestValidator
 */
final class MigrationPreviewTest extends TestCase
{
    public function testFingerprintIgnoresTransportAndOrderingButTracksAllEvidence(): void
    {
        $snapshot = $this->snapshot();
        $reordered = array_reverse($snapshot, true);
        $reordered['risks'] = array_reverse($snapshot['risks']);
        $reordered['capturedAt'] = 'later';
        $reordered['projection'] = 'selection';
        self::assertSame(Preview::fingerprint($snapshot), Preview::fingerprint($reordered));
        $reordered['risks'][0]['legacy']['score'] = 99;
        self::assertNotSame(Preview::fingerprint($snapshot), Preview::fingerprint($reordered));
        $reordered = $snapshot;
        $reordered['legacyCriteria']['scales'][0]['max'] = 8;
        self::assertNotSame(Preview::fingerprint($snapshot), Preview::fingerprint($reordered));
    }

    public function testInventoryOmitsEvidenceAndSelectionHonoursExplicitChildExclusion(): void
    {
        $snapshot = $this->snapshot();
        $before = serialize($snapshot);
        $inventory = Preview::inventory($snapshot);
        self::assertArrayNotHasKey('legacyCriteria', $inventory);
        self::assertNull($inventory['risks'][0]['owner']);
        self::assertSame('', $inventory['risks'][0]['narrative']);
        self::assertSame([], $inventory['risks'][0]['controls']);
        self::assertNull($inventory['risks'][0]['legacy']['score']);
        self::assertTrue($inventory['risks'][0]['legacy']['evaluated']);
        $scope = ['assetKeys' => ['instance:1'], 'excludedRiskKeys' => [], 'kind' => 'all', 'evaluation' => 'all'];
        self::assertSame(['information:1'], array_column(Preview::select($snapshot, $scope), 'key'));
        $scope['assetKeys'][] = 'instance:2';
        self::assertCount(2, Preview::select($snapshot, $scope));
        $scope['excludedRiskKeys'] = ['information:1'];
        self::assertSame(['operational:1'], array_column(Preview::select($snapshot, $scope), 'key'));
        $scope['evaluation'] = 'evaluated';
        self::assertSame([], Preview::select($snapshot, $scope));
        self::assertSame($before, serialize($snapshot));
        $candidate = Preview::candidate($snapshot['risks'][0]);
        self::assertSame([], $candidate['fields']['controlKeys']);
        self::assertSame('', $candidate['fields']['proposedOwner']);
        self::assertSame($candidate, Preview::candidate($snapshot['risks'][0]));
        self::assertSame(Preview::RULE_VERSION, $candidate['provenance']['mappingRuleVersion']);
    }

    public function testRejectsForeignAssetAndActorOverrides(): void
    {
        $scope = ['assetKeys' => ['instance:999'], 'excludedRiskKeys' => [], 'kind' => 'all', 'evaluation' => 'all'];
        try {
            Preview::select($this->snapshot(), $scope);
            self::fail('Foreign source key accepted');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $this->expectException(\InvalidArgumentException::class);
        Validator::validate(['fingerprint' => str_repeat('a', 64), 'scope' => $scope, 'anrId' => 99]);
    }

    public function testValidatorUsesBoundedEnumsAndDeduplicatesReferences(): void
    {
        $scope = ['assetKeys' => ['instance:1', 'instance:1'], 'excludedRiskKeys' => [], 'kind' => 'all', 'evaluation' => 'all'];
        self::assertSame(['instance:1'], Validator::validate(['scope' => $scope, 'fingerprint' => str_repeat('a', 64)])['scope']['assetKeys']);
        $scope['kind'] = 'anything';
        $this->expectException(\InvalidArgumentException::class);
        Validator::validate(['scope' => $scope, 'fingerprint' => str_repeat('a', 64)]);
    }

    public function testPreviewPolicyRequiresDirectAccessAndDevelopmentFlag(): void
    {
        $previous = [getenv('APP_ENV'), getenv('SCENARIO_MIGRATION_PREVIEW_ENABLED')];
        try {
            putenv('APP_ENV=development');
            putenv('SCENARIO_MIGRATION_PREVIEW_ENABLED=true');
            $anr = $this->createMock(Anr::class);
            $anr->method('getAnalysisType')->willReturn('asset');
            $anr->method('getStatus')->willReturn(Anr::STATUS_ACTIVE);
            $anr->method('isAnrSnapshot')->willReturn(false);
            self::assertFalse(Access::isPreviewSource($anr, null));
            self::assertTrue(Access::isPreviewSource($anr, $this->createMock(UserAnr::class)));
            putenv('APP_ENV=production');
            self::assertFalse(Access::isPreviewSource($anr, $this->createMock(UserAnr::class)));
        } finally {
            foreach (['APP_ENV', 'SCENARIO_MIGRATION_PREVIEW_ENABLED'] as $i => $name) {
                putenv($previous[$i] === false ? $name : $name . '=' . $previous[$i]);
            }
        }
    }

    public function testPurposeAndTokenExpiryAreEnforcedBySessionLookup(): void
    {
        $db = $this->createMock(Connection::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getConnection')->willReturn($db);
        $db->expects(self::once())->method('fetchAssociative')->with(
            self::callback(static fn (string $sql): bool => str_contains($sql, 'ss.purpose = ?')
                && str_contains($sql, 'ut.date_end > ?') && !str_contains($sql, 'anr_supervisors')),
            [hash('sha256', 'preview'), 'migration-preview', '2026-11-20 00:00:00', '2026-11-20 00:00:00']
        )->willReturn(false);
        $db->expects(self::never())->method('update');
        self::assertNull((new LegacyBridgeTable($em))->refreshActiveSession('preview', 'later', '2026-11-20 00:00:00', 'migration-preview'));
    }

    public function testExtractionCannotNestInsideAWriteTransaction(): void
    {
        $db = $this->createMock(Connection::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getConnection')->willReturn($db);
        $db->method('isTransactionActive')->willReturn(true);
        $db->expects(self::never())->method('executeStatement');
        $em->expects(self::never())->method('flush');
        $this->expectException(\RuntimeException::class);
        (new MigrationPreviewSourceTable($em))->readSource(1, 1);
    }

    public function testExtractionUsesOneReadOnlySnapshotAndNeverFlushes(): void
    {
        $db = $this->createMock(Connection::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getConnection')->willReturn($db);
        $db->method('isTransactionActive')->willReturn(false);
        $db->expects(self::exactly(2))->method('executeStatement')->withConsecutive(
            ['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'], ['SET TRANSACTION READ ONLY']
        );
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('commit');
        $db->expects(self::never())->method('insert');
        $db->expects(self::never())->method('update');
        $db->expects(self::never())->method('delete');
        $em->expects(self::never())->method('flush');
        $db->expects(self::once())->method('fetchAssociative')->with(
            self::callback(static fn (string $sql): bool => str_contains($sql, 'users_anrs')
                && str_contains($sql, 'snapshots') && str_contains($sql, "analysis_type = 'asset'")), [12, 7]
        )->willReturn(['id' => 12, 'uuid' => 'source', 'label' => 'Original title',
            'language' => 2, 'language_code' => 'fr']);
        $db->method('fetchOne')->willReturn(0);
        $db->method('fetchAllAssociative')->willReturn([]);
        $repository = $this->createMock(\Doctrine\ORM\EntityRepository::class);
        $repository->expects(self::once())->method('findBy')->with(['anr' => 12], ['id' => 'ASC'])->willReturn([]);
        $em->method('getRepository')->willReturn($repository);
        $source = (new MigrationPreviewSourceTable($em))->readSource(12, 7);
        self::assertSame('fr', $source['languageCode']);
        self::assertSame([], $source['risks']);
    }

    private function snapshot(): array
    {
        $risk = ['key' => 'information:1', 'kind' => 'information', 'title' => 'Source title', 'branch' => 'A',
            'assetPath' => 'A', 'narrative' => 'Private context', 'owner' => 'Source owner', 'controls' => [['key' => 'control:1']],
            'riskSource' => '', 'cause' => '', 'threat' => 'Threat', 'vulnerability' => 'Vulnerability', 'event' => '',
            'consequence' => '', 'subjects' => [['key' => 'instance:1']],
            'legacy' => ['evaluated' => true, 'score' => 12]];
        $second = array_replace($risk, ['key' => 'operational:1', 'kind' => 'operational', 'legacy' => ['evaluated' => false, 'score' => null]]);
        return ['capturedAt' => 'now', 'mappingRuleVersion' => Preview::RULE_VERSION,
            'assets' => [['key' => 'instance:1', 'riskKeys' => ['information:1'],
                'children' => [['key' => 'instance:2', 'riskKeys' => ['operational:1'], 'children' => []]]]],
            'risks' => [$risk, $second], 'legacyCriteria' => ['scales' => [['id' => 1, 'max' => 4]]]];
    }
}
