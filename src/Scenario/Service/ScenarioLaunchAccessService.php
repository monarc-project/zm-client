<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Scenario\Service;

use Monarc\Core\Scenario\Contract\AnalysisType;
use Monarc\FrontOffice\Entity\Anr;
use Monarc\FrontOffice\Entity\User;
use Monarc\FrontOffice\Entity\UserAnr;
use Monarc\FrontOffice\Service\AnrSupervisorService;
use Monarc\FrontOffice\Table\AnrTable;
use Monarc\FrontOffice\Table\UserAnrTable;

/**
 * Applies the same Scenario-analysis read rule to the legacy-to-Scenario UI
 * handoff as the API middleware: explicit ANR access or an active linked
 * supervisor role.
 */
final class ScenarioLaunchAccessService
{
    public static function migrationPreviewEnabled(): bool
    {
        return getenv('APP_ENV') === 'development'
            && getenv('SCENARIO_MIGRATION_PREVIEW_ENABLED') === 'true';
    }

    public static function isPreviewSource(Anr $anr, ?UserAnr $permission): bool
    {
        return self::migrationPreviewEnabled() && $permission !== null
            && $anr->getAnalysisType() === AnalysisType::ASSET
            && $anr->getStatus() === Anr::STATUS_ACTIVE && !$anr->isAnrSnapshot();
    }

    public function canPreviewMigration(User $user, int $anrId): bool
    {
        $anr = $this->anrTable->findById($anrId, false);

        return $anr instanceof Anr
            && self::isPreviewSource($anr, $this->userAnrTable->findByAnrAndUser($anr, $user));
    }

    public function __construct(
        private AnrTable $anrTable,
        private UserAnrTable $userAnrTable,
        private AnrSupervisorService $anrSupervisorService
    ) {
    }

    public function canOpen(User $user, int $anrId): bool
    {
        $anr = $this->anrTable->findById($anrId, false);
        if (!$anr instanceof Anr || $anr->getAnalysisType() !== AnalysisType::SCENARIO) {
            return false;
        }

        return $this->userAnrTable->findByAnrAndUser($anr, $user) !== null
            || $this->anrSupervisorService->findLinkedSupervisor($anr, $user) !== null;
    }
}
