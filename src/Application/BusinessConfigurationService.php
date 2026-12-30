<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Application;

use BridgeWork\FlowCore\Audit\AuditEvent;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Authorization\CapabilityPolicy;
use BridgeWork\FlowCore\Booking\ScheduleBlock;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Catalog\StaffMember;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Ports\AuditWriter;
use BridgeWork\FlowCore\Ports\ScheduleBlockRepository;
use BridgeWork\FlowCore\Ports\ServiceCatalogRepository;
use BridgeWork\FlowCore\Ports\StaffDirectoryRepository;
use BridgeWork\FlowCore\Ports\StaffScheduleRepository;
use BridgeWork\FlowCore\Ports\TenantBusinessHoursRepository;
use BridgeWork\FlowCore\Ports\TransactionManager;
use DateTimeImmutable;
use DomainException;

/**
 * Authorized reads and writes for tenant-owned business configuration.
 *
 * The host must construct this service with repositories, transaction manager,
 * and audit writer that share the same transactional database connection.
 */
final readonly class BusinessConfigurationService
{
    public function __construct(
        private ServiceCatalogRepository $services,
        private StaffDirectoryRepository $staff,
        private TenantBusinessHoursRepository $businessHours,
        private StaffScheduleRepository $staffSchedules,
        private ScheduleBlockRepository $scheduleBlocks,
        private TransactionManager $transactions,
        private AuditWriter $audit,
        private CapabilityPolicy $policy,
    ) {
    }

    /** @return list<ServiceDefinition> */
    public function listServices(TenantContext $context, bool $activeOnly = false): array
    {
        $this->authorize($context, 'service.read');

        return $this->services->listForTenant($context->tenantId, $activeOnly);
    }

    public function findService(TenantContext $context, string $serviceId): ?ServiceDefinition
    {
        $this->authorize($context, 'service.read');

        return $this->services->findForTenant($context->tenantId, $serviceId);
    }

    public function saveService(TenantContext $context, ServiceDefinition $service, DateTimeImmutable $now): void
    {
        $this->authorize($context, 'service.manage');
        $this->transactions->run(function () use ($context, $service, $now): void {
            $this->services->saveForTenant($context->tenantId, $service);
            $this->appendAudit($context, 'service.saved', 'service', $service->id, $now, [
                'active' => $service->active,
                'duration_seconds' => $service->durationSeconds,
                'currency' => $service->basePrice->currency,
            ]);
        });
    }

    /** @return list<StaffMember> */
    public function listStaff(TenantContext $context, bool $activeOnly = false): array
    {
        $this->authorize($context, 'staff.read');

        return $this->staff->listForTenant($context->tenantId, $activeOnly);
    }

    public function findStaff(TenantContext $context, string $staffId): ?StaffMember
    {
        $this->authorize($context, 'staff.read');

        return $this->staff->findForTenant($context->tenantId, $staffId);
    }

    public function saveStaff(TenantContext $context, StaffMember $member, DateTimeImmutable $now): void
    {
        $this->authorize($context, 'staff.manage');
        $this->transactions->run(function () use ($context, $member, $now): void {
            $this->staff->saveForTenant($context->tenantId, $member);
            $this->appendAudit($context, 'staff.saved', 'staff_member', $member->id, $now, [
                'active' => $member->active,
            ]);
        });
    }

    public function businessHours(TenantContext $context): ?WeeklySchedule
    {
        $this->authorize($context, 'schedule.read');

        return $this->businessHours->findForTenant($context->tenantId);
    }

    public function saveBusinessHours(TenantContext $context, WeeklySchedule $schedule, DateTimeImmutable $now): void
    {
        $this->authorize($context, 'schedule.manage');
        $this->transactions->run(function () use ($context, $schedule, $now): void {
            $this->businessHours->saveForTenant($context->tenantId, $schedule);
            $this->appendAudit($context, 'business_hours.saved', 'business_hours', $context->tenantId, $now, [
                'timezone' => $schedule->timezone(),
            ]);
        });
    }

    public function staffSchedule(TenantContext $context, string $staffId): ?WeeklySchedule
    {
        $this->authorize($context, 'schedule.read');
        if ($this->staff->findForTenant($context->tenantId, $staffId) === null) {
            return null;
        }

        return $this->staffSchedules->findForTenantStaff($context->tenantId, $staffId);
    }

    public function saveStaffSchedule(
        TenantContext $context,
        string $staffId,
        WeeklySchedule $schedule,
        DateTimeImmutable $now,
    ): void {
        $this->authorize($context, 'schedule.manage');
        if ($this->staff->findForTenant($context->tenantId, $staffId) === null) {
            throw new DomainException('Staff member was not found for this tenant.');
        }

        $this->transactions->run(function () use ($context, $staffId, $schedule, $now): void {
            $this->staffSchedules->saveForTenantStaff($context->tenantId, $staffId, $schedule);
            $this->appendAudit($context, 'staff_schedule.saved', 'staff_member', $staffId, $now, [
                'timezone' => $schedule->timezone(),
            ]);
        });
    }

    public function saveScheduleBlock(TenantContext $context, ScheduleBlock $block, DateTimeImmutable $now): void
    {
        $this->authorize($context, 'schedule.manage');
        if ($block->staffId !== null && $this->staff->findForTenant($context->tenantId, $block->staffId) === null) {
            throw new DomainException('Staff member was not found for this tenant.');
        }

        $this->transactions->run(function () use ($context, $block, $now): void {
            $this->scheduleBlocks->saveForTenant($context->tenantId, $block);
            $this->appendAudit($context, 'schedule_block.saved', 'schedule_block', $block->id, $now, [
                'staff_assigned' => $block->staffId !== null,
                'starts_at' => $block->timeRange->start->format(DATE_ATOM),
                'ends_at' => $block->timeRange->end->format(DATE_ATOM),
            ]);
        });
    }

    public function deleteScheduleBlock(TenantContext $context, string $blockId, DateTimeImmutable $now): bool
    {
        $this->authorize($context, 'schedule.manage');

        return $this->transactions->run(function () use ($context, $blockId, $now): bool {
            if (!$this->scheduleBlocks->deleteForTenant($context->tenantId, $blockId)) {
                return false;
            }
            $this->appendAudit($context, 'schedule_block.deleted', 'schedule_block', $blockId, $now, []);

            return true;
        });
    }

    private function authorize(TenantContext $context, string $capability): void
    {
        if (!$this->policy->allows($context->role, $capability)) {
            throw new AuthorizationException('Actor is not authorized to manage this business configuration.');
        }
    }

    /** @param array<string, scalar|null> $metadata */
    private function appendAudit(
        TenantContext $context,
        string $eventType,
        string $aggregateType,
        string $aggregateId,
        DateTimeImmutable $now,
        array $metadata,
    ): void {
        $this->audit->append(new AuditEvent(
            bin2hex(random_bytes(16)),
            $context->tenantId,
            $context->userId,
            $eventType,
            $aggregateType,
            $aggregateId,
            $now,
            $metadata,
        ));
    }
}
