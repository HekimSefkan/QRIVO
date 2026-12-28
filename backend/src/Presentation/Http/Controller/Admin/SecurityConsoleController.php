<?php

declare(strict_types=1);

namespace QRIVO\Presentation\Http\Controller\Admin;

use QRIVO\Application\Service\Security\RiskScoringService;
use QRIVO\Application\Service\Security\SecurityConsoleService;
use QRIVO\Application\Service\SecurityLogService;
use QRIVO\Domain\Enum\Permission;
use QRIVO\Infrastructure\Repository\Attendance\QrChallengeRepository;
use QRIVO\Infrastructure\Repository\Attendance\RiskAssessmentRepository;
use QRIVO\Infrastructure\Repository\AuditLogRepository;
use QRIVO\Infrastructure\Repository\LoginAttemptRepository;
use QRIVO\Infrastructure\Repository\Report\AttendanceReportRepository;
use QRIVO\Infrastructure\Repository\SecurityEventRepository;
use QRIVO\Infrastructure\Repository\SystemSettingRepository;
use QRIVO\Presentation\Http\BaseController;
use QRIVO\Presentation\Http\Request;
use QRIVO\Presentation\Http\Response\JsonResponse;

/**
 * Read-only data for the admin security console
 * (PROJECT_SPECIFICATION.md §6.15, SECURITY_RULES.md §8 / §10).
 *
 *   GET /api/v1/admin/security-summary
 *   GET /api/v1/admin/risk-assessments  ?risk_level= &min_score= &page= &per_page=
 *
 * Both require `security.event.view` (ADMIN / SUPER_ADMIN), checked before any
 * row is read. A refused caller is itself recorded as a security event.
 */
final class SecurityConsoleController extends BaseController
{
    public function summary(Request $request): JsonResponse
    {
        $this->authorize($request, 'view the security summary');

        return $this->success($this->service()->summary());
    }

    public function riskAssessments(Request $request): JsonResponse
    {
        $this->authorize($request, 'view risk assessments');

        $result = $this->service()->riskAssessments($request->getQuery());

        return JsonResponse::paginated($result['data'], $result['meta']);
    }

    private function authorize(Request $request, string $action): void
    {
        $this->authorization()->requirePermission(
            $this->authenticate($request),
            Permission::SECURITY_EVENT_VIEW,
            $action,
        );
    }

    private function service(): SecurityConsoleService
    {
        $securityEvents = new SecurityEventRepository($this->db);

        return new SecurityConsoleService(
            $this->logger,
            $securityEvents,
            new LoginAttemptRepository($this->db),
            new AttendanceReportRepository($this->db),
            new RiskAssessmentRepository($this->db),
            new RiskScoringService(
                $this->logger,
                new QrChallengeRepository($this->db),
                $securityEvents,
                new SystemSettingRepository($this->db),
                new SecurityLogService($this->logger, $securityEvents, new AuditLogRepository($this->db)),
                $this->config,
            ),
        );
    }
}
