<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Scenario\Service;

use DateTimeImmutable;
use DateTimeZone;
use Monarc\Core\Scenario\Feature\ScenarioCapability;
use Monarc\FrontOffice\Scenario\Exception\ScenarioHandoffException;
use Monarc\FrontOffice\Scenario\Table\LegacyBridgeTable;
use Monarc\FrontOffice\Scenario\Validator\LegacyHandoffRequestValidator;
use Monarc\FrontOffice\Table\UserTokenTable;

/** Persists opaque, one-time bridge records; legacy tokens and raw codes are never stored. */
final class LegacyBridgeService
{
    public const PURPOSE_WORKSPACE = 'scenario';
    public const PURPOSE_PREVIEW = 'migration-preview';
    public const PREVIEW_AUDIENCE = 'scenario-migration-preview';
    public const PREVIEW_RETURN_PATH = '/scenario/migration-preview/source';
    private const OFFICE = 'frontoffice';

    private const DEFAULT_SESSION_TTL_MINUTES = 480;

    private int $sessionTtlMinutes;

    private array $scenarioConfig;

    private int $authTtlMinutes;

    public function __construct(
        private LegacyBridgeTable $legacyBridgeTable,
        private UserTokenTable $userTokenTable,
        private ScenarioCapability $scenarioCapability,
        private ScenarioLaunchAccessService $scenarioLaunchAccessService,
        array $config
    ) {
        $this->scenarioConfig = $config['scenario'] ?? [];
        $this->authTtlMinutes = max(1, (int) ($config['monarc']['ttl'] ?? 20));
        $this->sessionTtlMinutes = $this->configuredSessionTtl();
    }

    /**
     * Dispatches the narrow HTTP bridge contract after the controller has
     * extracted request metadata. No controller needs to know bridge policy.
     *
     * @return array<string, int|string>
     */
    public function handle(
        string $path,
        mixed $data,
        ?string $legacyToken,
        ?string $serviceToken
    ): array {
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid Scenario handoff');
        }

        return match ($path) {
            '/api/scenario/v1/migration-preview/auth/issue',
            '/api/scenario/v1/migration-preview/auth/consume',
            '/api/scenario/v1/migration-preview/auth/resolve',
            '/api/scenario/v1/migration-preview/auth/revoke' => $this->previewRequest(
                $path,
                $data,
                $legacyToken,
                $serviceToken
            ),
            '/api/scenario/v1/auth/bridge/consume' => $this->consumeRequest($data, $serviceToken),
            '/api/scenario/v1/auth/session/resolve' => $this->resolveRequest($data, $serviceToken),
            '/api/scenario/v1/auth/session/revoke' => $this->revokeRequest($data, $serviceToken),
            '/api/scenario/v1/auth/bridge/issue' => $this->issueRequest($data, $legacyToken),
            default => throw new \RuntimeException('Invalid Scenario handoff'),
        };
    }

    public function issue(array $data, string $token, string $purpose = self::PURPOSE_WORKSPACE): array
    {
        $userToken = $this->userTokenTable->findByToken($token);
        if ($userToken === null || $userToken->getDateEnd() <= $this->utcDateTime()) {
            throw new ScenarioHandoffException(
                'legacy_session_expired',
                401,
                'Your MONARC session has expired. Please sign in again.'
            );
        }

        $user = $userToken->getUser();
        $anrId = $data['anrId'];
        if (!$this->scenarioCapability->isEnabled()) {
            throw new ScenarioHandoffException(
                'scenario_unavailable',
                403,
                'Scenario access is unavailable in this MONARC instance.'
            );
        }

        if (!($purpose === self::PURPOSE_PREVIEW
            ? $this->scenarioLaunchAccessService->canPreviewMigration($user, $anrId)
            : $this->scenarioLaunchAccessService->canOpen($user, $anrId))) {
            throw new ScenarioHandoffException(
                'scenario_access_forbidden',
                403,
                'You do not have permission to open this Scenario analysis.'
            );
        }

        $code = bin2hex(random_bytes(32));
        $expires = $this->utcExpiry('+5 minutes');
        $this->legacyBridgeTable->createHandoff(
            $code,
            $data['nonce'],
            $user->getId(),
            $anrId,
            self::OFFICE,
            $data['returnPath'],
            $expires,
            $token,
            $purpose === self::PURPOSE_PREVIEW ? self::PREVIEW_AUDIENCE : 'scenario-ui'
        );

        return [
            'code' => $code,
            'expiresAt' => $this->utcTimestamp($expires),
            'returnPath' => $data['returnPath'],
        ];
    }

    /** @return array<string, int|string> */
    public function consume(array $data, string $purpose = self::PURPOSE_WORKSPACE): array
    {
        $session = bin2hex(random_bytes(32));
        $expires = $this->utcExpiry(sprintf('+%d minutes', $this->sessionTtlMinutes));
        $handoff = $this->legacyBridgeTable->consumeHandoff(
            $data['code'],
            $data['nonce'],
            $data['audience'],
            $session,
            $expires,
            $this->utcNow(),
            $this->utcNow(),
            $purpose
        );
        if ($handoff === null) {
            throw new \RuntimeException('Invalid Scenario handoff');
        }

        return [
            'session' => $session,
            'subject' => (string) $handoff['userId'],
            'anrId' => $handoff['anrId'],
            'office' => $handoff['office'],
            'expiresAt' => $this->utcTimestamp($handoff['expiresAt']),
            'purpose' => $purpose,
        ];
    }

    /** @return array<string, int|string>|null */
    public function resolve(string $session, string $purpose = self::PURPOSE_WORKSPACE): ?array
    {
        if (!$this->scenarioCapability->isEnabled()
            || ($purpose === self::PURPOSE_PREVIEW && !ScenarioLaunchAccessService::migrationPreviewEnabled())) {
            $this->legacyBridgeTable->revokeSession($session, $purpose);

            return null;
        }

        $row = $this->legacyBridgeTable->refreshActiveSession(
            $session,
            $this->utcExpiry(sprintf('+%d minutes', $this->authTtlMinutes)),
            $this->utcNow(),
            $purpose
        );
        if ($row === null) {
            $this->legacyBridgeTable->revokeSession($session, $purpose);

            return null;
        }

        return [
            'subject' => (string) $row['user_id'],
            'anrId' => (int) $row['anr_id'],
            'office' => $row['office'],
            'expiresAt' => $this->utcTimestamp($row['expires_at']),
            'purpose' => $purpose,
        ];
    }

    public function revoke(string $session): void
    {
        $this->legacyBridgeTable->revokeSession($session);
    }

    /**
     * Resolves a BFF-held FrontOffice session for an internal request. The
     * service credential is never accepted from a browser route.
     *
     * @return array<string, int|string>|null
     */
    public function resolveInternalSession(
        string $session,
        ?string $serviceToken,
        string $purpose = self::PURPOSE_WORKSPACE
    ): ?array {
        $this->assertInternalCaller($serviceToken);

        return $this->resolve($session, $purpose);
    }

    private function previewRequest(string $path, array $data, ?string $token, ?string $serviceToken): array
    {
        if (!ScenarioLaunchAccessService::migrationPreviewEnabled() || !$this->scenarioCapability->isEnabled()) {
            throw new ScenarioHandoffException('preview_unavailable', 404, 'Migration preview is unavailable.');
        }
        if ($path === '/api/scenario/v1/migration-preview/auth/issue') {
            LegacyHandoffRequestValidator::issue($data, self::PREVIEW_RETURN_PATH);
            if ($token === null || $token === '') {
                throw new ScenarioHandoffException('legacy_session_expired', 401, 'Please sign in again.');
            }

            return $this->issue($data, $token, self::PURPOSE_PREVIEW);
        }
        $this->assertInternalCaller($serviceToken);
        if ($path === '/api/scenario/v1/migration-preview/auth/consume') {
            LegacyHandoffRequestValidator::consume($data, self::PREVIEW_AUDIENCE);

            return $this->consume($data, self::PURPOSE_PREVIEW);
        }
        LegacyHandoffRequestValidator::session($data);
        if ($path === '/api/scenario/v1/migration-preview/auth/revoke') {
            // Purpose-check before revocation prevents this endpoint accepting workspace credentials.
            if ($this->resolve($data['session'], self::PURPOSE_PREVIEW) === null) {
                throw new \RuntimeException('Invalid migration preview session');
            }
            $this->revoke($data['session']);

            return [];
        }
        $resolved = $this->resolve($data['session'], self::PURPOSE_PREVIEW);
        if ($resolved === null) {
            throw new \RuntimeException('Invalid migration preview session');
        }

        return $resolved;
    }

    public function revokeUserSessions(int $userId): void
    {
        $this->legacyBridgeTable->revokeUserSessions($userId);
    }

    /** @return array<string, int|string> */
    private function issueRequest(array $data, ?string $legacyToken): array
    {
        if ($legacyToken === null || $legacyToken === '') {
            throw new \RuntimeException('Invalid Scenario handoff');
        }

        LegacyHandoffRequestValidator::issue($data);

        return $this->issue($data, $legacyToken);
    }

    /** @return array<string, int|string> */
    private function consumeRequest(array $data, ?string $serviceToken): array
    {
        $this->assertInternalCaller($serviceToken);
        LegacyHandoffRequestValidator::consume($data);

        return $this->consume($data);
    }

    /** @return array<string, int|string> */
    private function resolveRequest(array $data, ?string $serviceToken): array
    {
        $this->assertInternalCaller($serviceToken);
        LegacyHandoffRequestValidator::session($data);
        $session = $this->resolve((string) $data['session']);
        if ($session === null) {
            throw new \RuntimeException('Invalid Scenario handoff');
        }

        return $session;
    }

    /** @return array<string, int|string> */
    private function revokeRequest(array $data, ?string $serviceToken): array
    {
        $this->assertInternalCaller($serviceToken);
        LegacyHandoffRequestValidator::session($data);
        $this->revoke((string) $data['session']);

        return [];
    }

    private function assertInternalCaller(?string $provided): void
    {
        $expected = $this->scenarioConfig['legacyBridgeServiceToken'] ?? null;
        if (!is_string($expected)
            || strlen($expected) < 32
            || !is_string($provided)
            || !hash_equals($expected, $provided)
        ) {
            throw new \RuntimeException('Invalid Scenario handoff');
        }
    }

    private function utcExpiry(string $modifier): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify($modifier)
            ->format('Y-m-d H:i:s');
    }

    private function utcNow(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    private function utcTimestamp(string $date): int
    {
        return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->getTimestamp();
    }

    private function utcDateTime(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function configuredSessionTtl(): int
    {
        $ttl = $this->scenarioConfig['sessionTtl'] ?? self::DEFAULT_SESSION_TTL_MINUTES;

        return is_numeric($ttl) ? max(1, (int) $ttl) : self::DEFAULT_SESSION_TTL_MINUTES;
    }
}
