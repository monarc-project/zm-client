<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Scenario\Controller;

use Laminas\Diactoros\Response\JsonResponse;
use Monarc\Core\Controller\Handler\AbstractRestfulControllerRequestHandler;
use Monarc\Core\Exception\ActionForbiddenException;
use Monarc\FrontOffice\Entity\Anr;
use Monarc\FrontOffice\Scenario\Service\MigrationPreviewService;
use Monarc\FrontOffice\Scenario\Validator\MigrationPreviewRequestValidator;

/** Exposes source inventory and non-persisted proposals after normal ACL and ANR validation. */
final class ApiMigrationPreviewController extends AbstractRestfulControllerRequestHandler
{
    public function __construct(private MigrationPreviewService $preview)
    {
    }

    public function getList()
    {
        return $this->respond();
    }

    public function create($data)
    {
        return $this->respond($data);
    }

    private function respond(mixed $data = null): JsonResponse
    {
        try {
            $anr = $this->getRequest()->getAttribute('anr');
            if (!$anr instanceof Anr) {
                throw new ActionForbiddenException('Source access is required.');
            }
            $proposal = str_ends_with($this->getRequest()->getUri()->getPath(), '/proposal');
            if ($this->getRequest()->getMethod() !== ($proposal ? 'POST' : 'GET')) {
                return new JsonResponse(['error' => ['code' => 'invalid_method', 'message' => 'Unsupported preview request.']], 405);
            }
            if ($proposal && !is_array($data)) {
                throw new \InvalidArgumentException('A preview scope is required.');
            }
            $result = $proposal ? $this->preview->proposal($anr, MigrationPreviewRequestValidator::validate($data))
                : $this->preview->source($anr);

            return new JsonResponse($result, 200, ['Cache-Control' => 'no-store, private']);
        } catch (ActionForbiddenException $exception) {
            return new JsonResponse(['error' => ['code' => 'source_forbidden', 'message' => $exception->getMessage()]], 403);
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => ['code' => 'source_changed', 'message' => $exception->getMessage()]], 409);
        } catch (\InvalidArgumentException|\OutOfRangeException $exception) {
            return new JsonResponse(['error' => ['code' => 'invalid_scope', 'message' => $exception->getMessage()]], 422);
        }
    }
}
