<?php

declare(strict_types=1);

use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\Money;
use BridgeWork\FlowCore\Visit\Visit;
use BridgeWork\FlowCore\Visit\VisitStatus;
require dirname(__DIR__) . '/vendor/autoload.php';

$service = new ServiceDefinition('consultation', 'Consultation', 1800, new Money(2500, 'EGP'));
$request = BookingRequest::forService(
    'demo-customer',
    $service,
    'demo-staff',
    new DateTimeImmutable('2026-12-30T09:00:00+02:00'),
);

$appointment = Appointment::fromRequest('demo-appointment', $request)
    ->transitionTo(BookingStatus::Confirmed)
    ->transitionTo(BookingStatus::CheckedIn);

$visit = Visit::fromAppointment(
    'demo-visit',
    $appointment,
    new DateTimeImmutable('2026-12-30T09:05:00+02:00'),
);

$visit = $visit->transitionTo(VisitStatus::InService, new DateTimeImmutable('2026-12-30T09:10:00+02:00'));
$visit = $visit->transitionTo(VisitStatus::ServiceCompleted, new DateTimeImmutable('2026-12-30T09:40:00+02:00'));
$visit = $visit->transitionTo(VisitStatus::AwaitingPayment, new DateTimeImmutable('2026-12-30T09:41:00+02:00'));
$visit = $visit->transitionTo(VisitStatus::Completed, new DateTimeImmutable('2026-12-30T09:45:00+02:00'));

printf("Visit %s: %s\n", $visit->id, $visit->status->value);
