<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Http;

use BridgeWork\FlowCore\Application\BusinessConfigurationService;
use BridgeWork\FlowCore\Authorization\AuthorizationException;
use BridgeWork\FlowCore\Booking\ScheduleBlock;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Booking\WeeklySchedule;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Catalog\StaffMember;
use BridgeWork\FlowCore\Identity\TenantContext;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use JsonException;
use PDOException;

final readonly class BusinessConfigurationController
{
    public function __construct(private BusinessConfigurationService $configuration)
    {
    }

    /**
     * TenantContext must be resolved by trusted authentication middleware before
     * this controller is called. Never construct it from request JSON.
     */
    public function handle(HttpRequest $request, TenantContext $context, DateTimeImmutable $now): HttpResponse
    {
        if (strlen($request->body) > 16384) {
            return HttpResponse::json(413, ['error' => 'Request too large.']);
        }

        try {
            return $this->dispatch($request, $context, $now);
        } catch (AuthorizationException) {
            return HttpResponse::json(403, ['error' => 'Operation is not permitted.']);
        } catch (DomainException) {
            return HttpResponse::json(409, ['error' => 'Configuration operation conflicts with current state.']);
        } catch (InvalidArgumentException) {
            return HttpResponse::json(422, ['error' => 'Configuration values are invalid.']);
        } catch (PDOException) {
            return HttpResponse::json(409, ['error' => 'Configuration conflicts with existing records.']);
        }
    }

    private function dispatch(HttpRequest $request, TenantContext $context, DateTimeImmutable $now): HttpResponse
    {
        $method = strtoupper($request->method);
        $path = rtrim($request->path, '/') ?: '/';

        if ($path === '/api/v1/services') {
            if ($method !== 'GET') return $this->methodNotAllowed('GET');
            return HttpResponse::json(200, [
                'services' => array_map(self::servicePayload(...), $this->configuration->listServices($context)),
            ]);
        }
        if (preg_match('#\A/api/v1/services/([^/]+)\z#', $path, $matches) === 1) {
            $id = rawurldecode($matches[1]);
            if ($method === 'GET') {
                $service = $this->configuration->findService($context, $id);
                return $service === null
                    ? HttpResponse::json(404, ['error' => 'Service not found.'])
                    : HttpResponse::json(200, ['service' => self::servicePayload($service)]);
            }
            if ($method === 'PUT') {
                $payload = $this->payload($request);
                if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
                $service = new ServiceDefinition(
                    $id,
                    self::requiredString($payload, 'name'),
                    self::requiredInt($payload, 'duration_seconds'),
                    new Money(self::requiredInt($payload, 'base_price_minor'), self::requiredString($payload, 'currency')),
                    self::optionalInt($payload, 'buffer_seconds', 0),
                    self::optionalBool($payload, 'active', true),
                );
                $this->configuration->saveService($context, $service, $now);
                return HttpResponse::json(200, ['service' => self::servicePayload($service)]);
            }
            return $this->methodNotAllowed('GET, PUT');
        }

        if ($path === '/api/v1/staff') {
            if ($method !== 'GET') return $this->methodNotAllowed('GET');
            return HttpResponse::json(200, [
                'staff' => array_map(self::staffPayload(...), $this->configuration->listStaff($context)),
            ]);
        }
        if (preg_match('#\A/api/v1/staff/([^/]+)/schedule\z#', $path, $matches) === 1) {
            $staffId = rawurldecode($matches[1]);
            if ($method === 'GET') {
                $schedule = $this->configuration->staffSchedule($context, $staffId);
                return $schedule === null
                    ? HttpResponse::json(404, ['error' => 'Staff schedule not found.'])
                    : HttpResponse::json(200, ['schedule' => self::schedulePayload($schedule)]);
            }
            if ($method === 'PUT') {
                $payload = $this->payload($request);
                if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
                $schedule = self::scheduleFromPayload($payload);
                $this->configuration->saveStaffSchedule($context, $staffId, $schedule, $now);
                return HttpResponse::json(200, ['schedule' => self::schedulePayload($schedule)]);
            }
            return $this->methodNotAllowed('GET, PUT');
        }
        if (preg_match('#\A/api/v1/staff/([^/]+)\z#', $path, $matches) === 1) {
            $id = rawurldecode($matches[1]);
            if ($method === 'GET') {
                $member = $this->configuration->findStaff($context, $id);
                return $member === null
                    ? HttpResponse::json(404, ['error' => 'Staff member not found.'])
                    : HttpResponse::json(200, ['staff_member' => self::staffPayload($member)]);
            }
            if ($method === 'PUT') {
                $payload = $this->payload($request);
                if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
                $member = new StaffMember(
                    $id,
                    self::requiredString($payload, 'name'),
                    self::optionalBool($payload, 'active', true),
                );
                $this->configuration->saveStaff($context, $member, $now);
                return HttpResponse::json(200, ['staff_member' => self::staffPayload($member)]);
            }
            return $this->methodNotAllowed('GET, PUT');
        }

        if ($path === '/api/v1/business-hours') {
            if ($method === 'GET') {
                $schedule = $this->configuration->businessHours($context);
                return $schedule === null
                    ? HttpResponse::json(404, ['error' => 'Business hours are not configured.'])
                    : HttpResponse::json(200, ['schedule' => self::schedulePayload($schedule)]);
            }
            if ($method === 'PUT') {
                $payload = $this->payload($request);
                if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
                $schedule = self::scheduleFromPayload($payload);
                $this->configuration->saveBusinessHours($context, $schedule, $now);
                return HttpResponse::json(200, ['schedule' => self::schedulePayload($schedule)]);
            }
            return $this->methodNotAllowed('GET, PUT');
        }

        if (preg_match('#\A/api/v1/schedule-blocks/([^/]+)\z#', $path, $matches) === 1) {
            $id = rawurldecode($matches[1]);
            if ($method === 'PUT') {
                $payload = $this->payload($request);
                if ($payload === null) return HttpResponse::json(400, ['error' => 'Invalid JSON request.']);
                $staffId = $payload['staff_id'] ?? null;
                if ($staffId !== null && !is_string($staffId)) {
                    return HttpResponse::json(400, ['error' => 'Invalid staff_id.']);
                }
                $block = new ScheduleBlock(
                    $id,
                    $staffId,
                    new TimeRange(
                        self::requiredDateTime($payload, 'starts_at'),
                        self::requiredDateTime($payload, 'ends_at'),
                    ),
                    self::requiredString($payload, 'reason'),
                );
                $this->configuration->saveScheduleBlock($context, $block, $now);
                return HttpResponse::json(200, ['schedule_block' => self::blockPayload($block)]);
            }
            if ($method === 'DELETE') {
                return $this->configuration->deleteScheduleBlock($context, $id, $now)
                    ? new HttpResponse(204, ['Cache-Control' => 'no-store'])
                    : HttpResponse::json(404, ['error' => 'Schedule block not found.']);
            }
            return $this->methodNotAllowed('PUT, DELETE');
        }

        return HttpResponse::json(404, ['error' => 'Not found.']);
    }

    /** @return array<string, mixed>|null */
    private function payload(HttpRequest $request): ?array
    {
        try {
            $decoded = json_decode($request->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $payload */
    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('A non-empty ' . $key . ' value is required.');
        }

        return trim($value);
    }

    /** @param array<string, mixed> $payload */
    private static function requiredInt(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;
        if (!is_int($value)) {
            throw new InvalidArgumentException('An integer ' . $key . ' value is required.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function optionalInt(array $payload, string $key, int $default): int
    {
        $value = $payload[$key] ?? $default;
        if (!is_int($value)) {
            throw new InvalidArgumentException('An integer ' . $key . ' value is required.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function optionalBool(array $payload, string $key, bool $default): bool
    {
        $value = $payload[$key] ?? $default;
        if (!is_bool($value)) {
            throw new InvalidArgumentException('A boolean ' . $key . ' value is required.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function requiredDateTime(array $payload, string $key): DateTimeImmutable
    {
        $value = self::requiredString($payload, $key);
        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('A valid ' . $key . ' date-time is required.', 0, $error);
        }
    }

    /** @param array<string, mixed> $payload */
    private static function scheduleFromPayload(array $payload): WeeklySchedule
    {
        $timezone = self::requiredString($payload, 'timezone');
        $windows = $payload['windows'] ?? null;
        if (!is_array($windows)) {
            throw new InvalidArgumentException('Schedule windows must be an object.');
        }

        return new WeeklySchedule($windows, $timezone);
    }

    /** @return array<string, mixed> */
    private static function servicePayload(ServiceDefinition $service): array
    {
        return [
            'id' => $service->id,
            'name' => $service->name,
            'duration_seconds' => $service->durationSeconds,
            'base_price_minor' => $service->basePrice->minor,
            'currency' => $service->basePrice->currency,
            'buffer_seconds' => $service->bufferSeconds,
            'active' => $service->active,
        ];
    }

    /** @return array<string, mixed> */
    private static function staffPayload(StaffMember $member): array
    {
        return ['id' => $member->id, 'name' => $member->name, 'active' => $member->active];
    }

    /** @return array<string, mixed> */
    private static function schedulePayload(WeeklySchedule $schedule): array
    {
        return ['timezone' => $schedule->timezone(), 'windows' => $schedule->windows()];
    }

    /** @return array<string, mixed> */
    private static function blockPayload(ScheduleBlock $block): array
    {
        return [
            'id' => $block->id,
            'staff_id' => $block->staffId,
            'starts_at' => $block->timeRange->start->format(DATE_ATOM),
            'ends_at' => $block->timeRange->end->format(DATE_ATOM),
            'reason' => $block->reason,
        ];
    }

    private function methodNotAllowed(string $allow): HttpResponse
    {
        return HttpResponse::json(405, ['error' => 'Method not allowed.'], ['Allow' => $allow]);
    }
}
