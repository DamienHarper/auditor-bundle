<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\AuditorBundle\Tests\Integrity\IntegrityScheduleTest;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Symfony Scheduler schedule dispatching SealAuditLogsMessage on the configured cron expression.
 *
 * Only registered when "providers.doctrine.integrity.checkpoint.schedule" is set; run it with
 * "bin/console messenger:consume scheduler_dh_auditor_integrity".
 *
 * @see IntegrityScheduleTest
 */
final class IntegritySchedule implements ScheduleProviderInterface
{
    public const string NAME = 'dh_auditor_integrity';

    private ?Schedule $schedule = null;

    public function __construct(private readonly string $cronExpression) {}

    public function getSchedule(): Schedule
    {
        return $this->schedule ??= new Schedule()->add(RecurringMessage::cron($this->cronExpression, new SealAuditLogsMessage()));
    }
}
