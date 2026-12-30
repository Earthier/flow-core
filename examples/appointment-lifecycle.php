<?php

declare(strict_types=1);

use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\Money;
require dirname(__DIR__) . '/vendor/autoload.php';

$service = new ServiceDefinition(
    id: 'consultation',
    name: 'Consultation',
    durationSeconds: 1800,
    basePrice: new Money(2500, 'EGP'),
    bufferSeconds: 300,
);

$request = BookingRequest::forService(
    customerId: 'demo-customer',
    service: $service,
    staffId: 'demo-staff',
    startsAt: new DateTimeImmutable('2026-12-30T09:00:00+02:00'),
);

$appointment = Appointment::fromRequest('demo-appointment', $request);
$confirmed = $appointment->transitionTo(BookingStatus::Confirmed);

printf(
    "Appointment %s: %s, %s to %s\n",
    $confirmed->id,
    $confirmed->status->value,
    $confirmed->scheduledTime->start->format(DATE_ATOM),
    $confirmed->scheduledTime->end->format(DATE_ATOM),
);
