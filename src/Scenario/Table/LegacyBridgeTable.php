<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Scenario\Table;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Throwable;

/**
 * Owns the Scenario bridge persistence on the FrontOffice client database.
 *
 * This table is built through ClientEntityManagerFactory, so all handoffs and
 * sessions use orm_cli. Raw database access must stay in this class.
 */
final class LegacyBridgeTable
{
    private Connection $connection;

    public function __construct(EntityManager $entityManager)
    {
        $this->connection = $entityManager->getConnection();
    }

    public function isReady(): bool
    {
        try {
            $this->connection->executeQuery('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function createHandoff(
        string $code,
        string $nonce,
        int $userId,
        int $anrId,
        string $office,
        string $returnPath,
        string $expiresAt,
        string $legacyToken,
        string $audience = 'scenario-ui'
    ): void {
        $this->connection->insert('scenario_legacy_handoffs', [
            'code_digest' => hash('sha256', $code),
            'nonce_digest' => hash('sha256', $nonce),
            'user_id' => $userId,
            'anr_id' => $anrId,
            'office' => $office,
            'audience' => $audience,
            'return_path' => $returnPath,
            'expires_at' => $expiresAt,
            // The source token never leaves the authenticated legacy request.
            'legacy_token_digest' => hash('sha256', $legacyToken),
        ]);
    }

    /**
     * Atomically consumes a handoff and creates its Scenario session.
     *
     * @return array{userId: int, anrId: int, office: string, expiresAt: string}|null
     */
    public function consumeHandoff(
        string $code,
        string $nonce,
        string $audience,
        string $session,
        string $sessionExpiresAt,
        string $scenarioCurrentAt,
        string $legacyCurrentAt,
        string $purpose = 'scenario'
    ): ?array {
        $transactionStarted = false;
        try {
            $this->connection->beginTransaction();
            $transactionStarted = true;
            $row = $this->connection->fetchAssociative(
                'SELECT * FROM scenario_legacy_handoffs WHERE code_digest = ? FOR UPDATE',
                [hash('sha256', $code)]
            );
            if (!$row
                || $row['consumed_at']
                || $row['expires_at'] <= $scenarioCurrentAt
                || $row['audience'] !== $audience
                || $audience !== ($purpose === 'migration-preview' ? 'scenario-migration-preview' : 'scenario-ui')
                || $row['office'] !== 'frontoffice'
                || strlen($row['legacy_token_digest']) !== 64
                || !hash_equals($row['nonce_digest'], hash('sha256', $nonce))
            ) {
                $this->connection->rollBack();

                return null;
            }

            if ($this->connection->update(
                'scenario_legacy_handoffs',
                ['consumed_at' => gmdate('Y-m-d H:i:s')],
                ['id' => $row['id'], 'consumed_at' => null]
            ) !== 1) {
                $this->connection->rollBack();

                return null;
            }

            $legacyTokenId = $this->connection->fetchOne(
                'SELECT ut.id FROM users u '
                . 'INNER JOIN user_tokens ut ON ut.user_id = u.id '
                . 'WHERE u.id = ? AND u.status = 1 AND SHA2(ut.token, 256) = ? '
                . 'AND ut.date_end > ? AND ' . $this->analysisAccessSqlCondition('u.id', '?', $purpose)
                . 'LIMIT 1 FOR UPDATE',
                [$row['user_id'], $row['legacy_token_digest'], $legacyCurrentAt, $row['anr_id'], $row['anr_id']]
            );
            if ($legacyTokenId === false) {
                $this->connection->rollBack();

                return null;
            }

            $this->connection->insert('scenario_sessions', [
                'session_digest' => hash('sha256', $session),
                'legacy_token_digest' => $row['legacy_token_digest'],
                'user_id' => $row['user_id'],
                'anr_id' => $row['anr_id'],
                'office' => $row['office'],
                'purpose' => $purpose,
                // This is a hard Scenario-session lifetime. The source token
                // retains its normal sliding MONARC lifetime on resolve.
                'expires_at' => $sessionExpiresAt,
            ]);
            $this->connection->commit();
            $transactionStarted = false;

            return [
                'userId' => (int) $row['user_id'],
                'anrId' => (int) $row['anr_id'],
                'office' => $row['office'],
                'expiresAt' => $sessionExpiresAt,
            ];
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->connection->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Re-authorises a Scenario session and renews its source MONARC token in
     * one transaction. The opaque Scenario session is never an identity
     * source: all current user, ANR and source-token checks happen here before
     * the normal sliding expiry is written.
     *
     * @return array{user_id: int, anr_id: int, office: string, expires_at: string}|null
     */
    public function refreshActiveSession(
        string $session,
        string $legacyTokenExpiresAt,
        string $scenarioCurrentAt,
        string $purpose = 'scenario'
    ): ?array {
        $transactionStarted = false;
        try {
            $this->connection->beginTransaction();
            $transactionStarted = true;
            $row = $this->connection->fetchAssociative(
                'SELECT ss.user_id, ss.anr_id, ss.office, ss.expires_at, ut.id AS legacy_token_id '
                . 'FROM scenario_sessions ss '
                . 'INNER JOIN users u ON u.id = ss.user_id AND u.status = 1 '
                . 'INNER JOIN user_tokens ut ON ut.user_id = u.id '
                . 'AND SHA2(ut.token, 256) = ss.legacy_token_digest '
                . 'WHERE ss.session_digest = ? AND ss.purpose = ? AND ss.office = \'frontoffice\' AND ss.revoked_at IS NULL '
                . 'AND ss.expires_at > ? AND '
                . $this->analysisAccessSqlCondition('u.id', 'ss.anr_id', $purpose)
                . ($purpose === 'migration-preview' ? ' AND ut.date_end > ? ' : ' ')
                . 'LIMIT 1 FOR UPDATE',
                $purpose === 'migration-preview'
                    ? [hash('sha256', $session), $purpose, $scenarioCurrentAt, $scenarioCurrentAt]
                    : [hash('sha256', $session), $purpose, $scenarioCurrentAt]
            );
            if (!$row) {
                $this->connection->rollBack();

                return null;
            }

            $this->connection->update(
                'user_tokens',
                ['date_end' => $legacyTokenExpiresAt],
                ['id' => $row['legacy_token_id']]
            );

            $this->connection->commit();
            $transactionStarted = false;

            unset($row['legacy_token_id']);

            /** @var array{user_id: int, anr_id: int, office: string, expires_at: string} $row */
            return $row;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->connection->rollBack();
            }

            throw $exception;
        }
    }

    public function revokeSession(string $session, ?string $purpose = null): void
    {
        $this->connection->update(
            'scenario_sessions',
            ['revoked_at' => gmdate('Y-m-d H:i:s')],
            ['session_digest' => hash('sha256', $session)] + ($purpose === null ? [] : ['purpose' => $purpose])
        );
    }

    public function revokeUserSessions(int $userId): void
    {
        $this->connection->executeStatement(
            'UPDATE scenario_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL',
            [$userId]
        );
    }

    /**
     * An active linked supervisor has the same Scenario analysis read access
     * as a user with an explicit users_anrs record.
     */
    private function analysisAccessSqlCondition(string $userId, string $anrId, string $purpose = 'scenario'): string
    {
        if ($purpose === 'migration-preview') {
            // Preview requires full-analysis read access; supervisor-only delegated access is narrower.
            return '(EXISTS (SELECT 1 FROM users_anrs ua '
                . sprintf('WHERE ua.user_id = %s AND ua.anr_id = %s)', $userId, $anrId)
                . ' AND EXISTS (SELECT 1 FROM anrs source '
                . sprintf("WHERE source.id = %s AND source.analysis_type = 'asset' AND source.status = 1 ", $anrId)
                . 'AND NOT EXISTS (SELECT 1 FROM snapshots s WHERE s.anr_id = source.id)))';
        }

        return '(EXISTS (SELECT 1 FROM users_anrs ua '
            . sprintf('WHERE ua.user_id = %s AND ua.anr_id = %s)', $userId, $anrId)
            . ' OR EXISTS (SELECT 1 FROM anr_supervisors supervisor '
            . sprintf(
                'WHERE supervisor.linked_user_id = %s AND supervisor.anr_id = %s AND supervisor.is_active = 1)',
                $userId,
                $anrId
            )
            . ')';
    }
}
