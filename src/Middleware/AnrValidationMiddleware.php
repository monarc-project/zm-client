<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2024 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Middleware;

use DateTime;
use Doctrine\ORM\EntityNotFoundException;
use Fig\Http\Message\StatusCodeInterface;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Http\Request;
use Laminas\Router\RouteMatch;
use Monarc\Core\Entity\AnrSuperClass;
use Monarc\Core\Service\ConnectedUserService;
use Monarc\FrontOffice\CronTask\Service\CronTaskService;
use Monarc\FrontOffice\Entity;
use Monarc\FrontOffice\Service\AnrSupervisorService;
use Monarc\FrontOffice\Table;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class AnrValidationMiddleware implements MiddlewareInterface
{
    private const DELEGATED_RISK_MONITORING_FIELDS = [
        'lastReviewDate',
        'nextReassessmentDate',
        'reassessmentTriggerIds',
        'reviewFrequency',
    ];

    private const DELEGATED_RISK_RESIDUAL_ACCEPTANCE_FIELDS = [
        'residualRiskDecision',
        'residualRiskDecidedAt',
        'residualRiskJustification',
        'residualAcceptancePerformedByName',
        'residualAcceptancePerformedByEmail',
        'residualAcceptancePerformedOnBehalf',
    ];

    private ConnectedUserService $connectedUserService;

    private ?Entity\User $connectedUser = null;

    public function __construct(
        private Table\AnrTable $anrTable,
        private Table\UserAnrTable $userAnrTable,
        private Table\InstanceTable $instanceTable,
        private Table\InstanceRiskTable $instanceRiskTable,
        private Table\InstanceRiskOpTable $instanceRiskOpTable,
        private AnrSupervisorService $anrSupervisorService,
        private CronTaskService $cronTaskService,
        private ResponseFactory $responseFactory,
        ConnectedUserService $connectedUserService
    ) {
        $this->connectedUserService = $connectedUserService;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $connectedUser = $this->connectedUserService->getConnectedUser();
        if (!$connectedUser instanceof Entity\User) {
            return $this->responseFactory->createResponse(StatusCodeInterface::STATUS_FORBIDDEN);
        }
        $this->connectedUser = $connectedUser;
        /** @var RouteMatch $routeMatch */
        $routeMatch = $request->getAttribute(RouteMatch::class);

        /* Exclude from validation getList and create of /api/client-anr/[:anrid]. */
        if ($this->isRouteAndRequestExcludedFromValidation($routeMatch, $request)) {
            return $handler->handle($request);
        }

        /* Retrieving anr ID from all the routes where /[:anrid]/ is presented in the route. */
        $anrId = $routeMatch->getMatchedRouteName() === 'monarc_api_client_anr'
            ? (int)$routeMatch->getParam('id')
            : (int)$routeMatch->getParam('anrid');
        if ($anrId === 0 && $routeMatch->getMatchedRouteName() === 'monarc_api_duplicate_client_anr') {
            /* Anr ID for the route 'client-duplicate-anr' is passed in the json body as "anr". */
            $anrId = (int)(json_decode((string)$request->getBody(), true, 512, JSON_THROW_ON_ERROR)['anr'] ?? 0);
        }

        try {
            /** @var Entity\Anr $anr */
            $anr = $this->anrTable->findById($anrId);
        } catch (EntityNotFoundException) {
            return $this->responseFactory->createResponse(
                StatusCodeInterface::STATUS_NOT_FOUND,
                sprintf('Analysis with ID "%s" was not found.', $anrId)
            );
        }

        $result = $this->validateAnrStatusAndGetResponseIfInvalid($anr, $request, $routeMatch->getMatchedRouteName());
        if ($result !== null) {
            return $result;
        }

        /* Ensure the record of the anr is presented in the table, means at least read permissions are allowed.
         * It's necessary e.g. for the "monarc_api_duplicate_client_anr" route. */
        $userAnr = $this->userAnrTable->findByAnrAndUser($anr, $this->connectedUser);
        /* Supervisor view access is also allowed even if there is no explicit permission for the anr. */
        $hasSupervisorViewAccess = $this->anrSupervisorService
            ->findLinkedSupervisor($anr, $this->connectedUser) !== null;
        $hasSnapshotSupervisorViewAccess = $anr->isAnrSnapshot()
            && $anr->getSnapshot() !== null
            && $this->anrSupervisorService->findLinkedSupervisor(
                $anr->getSnapshot()->getAnrReference(),
                $this->connectedUser
            ) !== null;
        if (($userAnr === null && !$anr->isAnrSnapshot() && !$hasSupervisorViewAccess)
            /* There are no permissions set for snapshots,
            so it's necessary to validate the referenced analysis has the access for the user at least to read. */
            || ($anr->isAnrSnapshot()
                && (
                    ($request->getMethod() !== Request::METHOD_GET
                        && !$this->isPostAuthorizedForRoute($routeMatch->getMatchedRouteName(), $request->getMethod())
                    )
                    || $this->userAnrTable
                        ->findByAnrAndUser(
                            $anr->getSnapshot()->getAnrReference(),
                            $this->connectedUser
                        ) === null
                        && !$hasSnapshotSupervisorViewAccess
                )
            )
        ) {
            return $this->responseFactory->createResponse(
                StatusCodeInterface::STATUS_FORBIDDEN,
                sprintf('Analysis with ID %s is not accessible for view.', $anrId)
            );
        }

        /* A batch of routes has to be excluded from post (isPostAuthorizedForRoute) to bypass forbidden response. */
        /* Supervisor is allowed to modify specific fields of risks, even if there is no explicit permission
            for the anr. Depends on the relation to the risk (Risk Owner or Approver). */
        if ($request->getMethod() !== Request::METHOD_GET
            && ($userAnr === null || !$userAnr->hasWriteAccess())
            && !$this->isDelegatedRiskFieldUpdateAuthorized($routeMatch, $request, $anr)
            && !$this->isResidualRiskApprovalAuthorized($routeMatch, $request->getMethod(), $anr)
            && !$this->isRisksManagementBatchUpdateAuthorized(
                $routeMatch->getMatchedRouteName(),
                $request->getMethod(),
                $anr
            )
            && !$this->isPostAuthorizedForRoute($routeMatch->getMatchedRouteName(), $request->getMethod())
        ) {
            return $this->responseFactory->createResponse(
                StatusCodeInterface::STATUS_FORBIDDEN,
                sprintf('Analysis with ID %s is not accessible for any modifications.', $anrId)
            );
        }

        $request = $request->withAttribute('anr', $anr);

        return $handler->handle($request);
    }

    private function isRouteAndRequestExcludedFromValidation(RouteMatch $route, ServerRequestInterface $request): bool
    {
        /* The creation of anr or getList is called without anr ID, route "monarc_api_client_anr". */
        return $route->getMatchedRouteName() === 'monarc_api_client_anr'
            && \in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_POST], true)
            && $route->getParam('id') === null;
    }

    /**
     * Even if user has view only permission to the analysis, it's allowed to perform export or generate deliverable.
     */
    private function isPostAuthorizedForRoute(string $routeName, string $method)
    {
        return $method === Request::METHOD_POST
            && ($routeName === 'scenario_v1_migration_proposal' // read-only projection, no plan/target writes
                || $routeName === 'monarc_api_global_client_anr/export' // export ANR
                || $routeName === 'monarc_api_global_client_anr/instance_export' // export Instance
                || $routeName === 'monarc_api_global_client_anr/objects_export' // export Object
                || $routeName === 'monarc_api_global_client_anr/deliverable' // generate Report
                || $routeName === 'monarc_api_duplicate_client_anr' // duplicate anr when read only access.
            );
    }

    private function isResidualRiskApprovalAuthorized(RouteMatch $routeMatch, string $method, Entity\Anr $anr): bool
    {
        if ($method !== Request::METHOD_POST || $anr->isAnrSnapshot()) {
            return false;
        }

        $routeName = $routeMatch->getMatchedRouteName();
        $legacyAcceptanceRouteNames = [
            'monarc_api_global_client_anr/instance_risk_residual_acceptance',
            'monarc_api_global_client_anr/instance_risk_op_residual_acceptance',
        ];
        $isScenarioAcceptanceRoute = $routeName === 'scenario_v1_anr_risk_scenario_assessments'
            && $routeMatch->getParam('resource') === 'acceptances';
        if (!in_array($routeName, $legacyAcceptanceRouteNames, true) && !$isScenarioAcceptanceRoute) {
            return false;
        }

        return $this->anrSupervisorService->userHasLinkedRole(
            $anr,
            $this->connectedUser,
            Entity\AnrSupervisorRole::ROLE_RESIDUAL_RISK_APPROVER
        );
    }

    private function isRisksManagementBatchUpdateAuthorized(string $routeName, string $method, Entity\Anr $anr): bool
    {
        if ($method !== Request::METHOD_POST || $anr->isAnrSnapshot()) {
            return false;
        }

        if ($routeName !== 'monarc_api_global_client_anr/risks_management/batch_update') {
            return false;
        }

        return $this->anrSupervisorService->userHasLinkedRole(
            $anr,
            $this->connectedUser,
            Entity\AnrSupervisorRole::ROLE_RISK_OWNER
        ) || $this->anrSupervisorService->userHasLinkedRole(
            $anr,
            $this->connectedUser,
            Entity\AnrSupervisorRole::ROLE_RESIDUAL_RISK_APPROVER
        );
    }

    private function isDelegatedRiskFieldUpdateAuthorized(
        RouteMatch $routeMatch,
        ServerRequestInterface $request,
        Entity\Anr $anr
    ): bool {
        if ($request->getMethod() !== Request::METHOD_PATCH || $anr->isAnrSnapshot()) {
            return false;
        }

        $data = $request->getParsedBody();
        if (empty($data)) {
            $data = json_decode((string)$request->getBody(), true);
        }
        if (empty($data)) {
            return false;
        }

        $routeName = $routeMatch->getMatchedRouteName();
        $riskId = (int)$routeMatch->getParam('id');
        if ($riskId <= 0) {
            return false;
        }

        $risk = match ($routeName) {
            'monarc_api_global_client_anr/instance_risk' => $this->instanceRiskTable->findByIdAndAnr($riskId, $anr),
            'monarc_api_global_client_anr/instance_risk_op' => $this->instanceRiskOpTable
                ->findByIdAndAnr($riskId, $anr),
            default => null,
        };
        if ($risk === null) {
            return false;
        }

        $riskOwnerSupervisor = $risk->getRiskOwnerSupervisor();
        $residualApproverSupervisor = $this->getEffectiveResidualApproverSupervisor($risk);

        $allowedFields = [];
        if ($this->isCurrentUserLinkedToSupervisor($riskOwnerSupervisor)) {
            $allowedFields = array_merge($allowedFields, self::DELEGATED_RISK_MONITORING_FIELDS);
        }

        if ($this->isCurrentUserLinkedToSupervisor($residualApproverSupervisor)) {
            $allowedFields = array_merge($allowedFields, self::DELEGATED_RISK_RESIDUAL_ACCEPTANCE_FIELDS);
        }

        return $this->hasOnlyDelegatedEditableFields($data, array_values(array_unique($allowedFields)));
    }

    private function hasOnlyDelegatedEditableFields(array $data, array $allowedFields): bool
    {
        if ($allowedFields === []) {
            return false;
        }

        foreach (array_keys($data) as $field) {
            if (!in_array($field, $allowedFields, true)) {
                return false;
            }
        }

        return true;
    }

    private function getEffectiveResidualApproverSupervisor(
        Entity\InstanceRisk|Entity\InstanceRiskOp $risk
    ): ?Entity\AnrSupervisor {
        if ($risk->isResidualAcceptanceUseRiskOwner()) {
            return $risk->getRiskOwnerSupervisor();
        }

        return $risk->getResidualAcceptanceApproverSupervisor();
    }

    private function isCurrentUserLinkedToSupervisor(?Entity\AnrSupervisor $supervisor): bool
    {
        $linkedUser = $supervisor?->getLinkedUser();
        if ($linkedUser !== null && $linkedUser->getId() === $this->connectedUser->getId()) {
            return true;
        }

        return false;
    }

    /**
     * Validates the anr status for NON GET method requests exclude DELETE (cancellation of background import).
     * @throws \JsonException
     */
    private function validateAnrStatusAndGetResponseIfInvalid(
        Entity\Anr $anr,
        ServerRequestInterface $request,
        string $routeName
    ): ?ResponseInterface {
        /* GET requests are always allowed and cancellation of import (delete import process -> PID). */
        if ($request->getMethod() === Request::METHOD_GET
            || ($request->getMethod() === Request::METHOD_DELETE
                && $routeName === 'monarc_api_global_client_anr/instance_import'
            )
        ) {
            return null;
        }

        if ($anr->isActive()) {
            return null;
        }

        /* Allow deleting anr if the status is waiting for import or there is an import error. */
        if ($routeName === 'monarc_api_client_anr'
            && $request->getMethod() === Request::METHOD_DELETE
            && ($anr->getStatus() === AnrSuperClass::STATUS_IMPORT_ERROR
                || $anr->getStatus() === AnrSuperClass::STATUS_AWAITING_OF_IMPORT
            )
        ) {
            return null;
        }

        /* Allow to restore a snapshot if there is an import error. */
        if ($routeName === 'monarc_api_global_client_anr/snapshot_restore'
            && $anr->getStatus() === AnrSuperClass::STATUS_IMPORT_ERROR
            && $request->getMethod() === Request::METHOD_POST
        ) {
            return null;
        }

        $result = [
            'status' => $anr->getStatusName(),
            'importStatus' => [],
        ];

        if ($anr->getStatus() === AnrSuperClass::STATUS_UNDER_IMPORT) {
            $importCronTask = $this->cronTaskService->getLatestTaskByNameWithParam(
                Entity\CronTask::NAME_INSTANCE_IMPORT,
                ['anrId' => $anr->getId()]
            );
            if ($importCronTask !== null && $importCronTask->getStatus() === Entity\CronTask::STATUS_IN_PROGRESS) {
                $timeDiff = $importCronTask->getUpdatedAt() !== null
                    ? $importCronTask->getUpdatedAt()->diff(new DateTime())
                    : $importCronTask->getCreatedAt()->diff(new DateTime());
                $instancesNumber = $this->instanceTable->countByAnrIdFromDate(
                    $anr->getId(),
                    $importCronTask->getUpdatedAt() ?? $importCronTask->getCreatedAt()
                );
                $result['importStatus'] = [
                    'executionTime' => $timeDiff->h . ' hours ' . $timeDiff->i . ' min ' . $timeDiff->s . ' sec',
                    'createdInstances' => $instancesNumber,
                ];
            }
        } elseif ($anr->getStatus() === AnrSuperClass::STATUS_IMPORT_ERROR) {
            $importCronTask = $this->cronTaskService->getLatestTaskByNameWithParam(
                Entity\CronTask::NAME_INSTANCE_IMPORT,
                ['anrId' => $anr->getId()]
            );
            if ($importCronTask !== null && $importCronTask->getStatus() === Entity\CronTask::STATUS_FAILURE) {
                $result['importStatus'] = ['errorMessage' => $importCronTask->getResultMessage()];
            }
        }

        return $this->responseFactory->createResponse(
            StatusCodeInterface::STATUS_CONFLICT,
            json_encode($result, JSON_THROW_ON_ERROR)
        );
    }
}
