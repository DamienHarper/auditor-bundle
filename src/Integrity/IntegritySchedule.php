<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\AuditorBundle\Tests\Integrity\IntegrityScheduleTest;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Symfony Scheduler schedule dispatching SealAuditLogsMessage and VerifyAuditLogsMessage on their cron expressions.
 *
 * Only registered when "providers.doctrine.integrity.checkpoint.schedule" or "providers.doctrine.integrity.verify.schedule"
 * is set; run it with "bin/console messenger:consume scheduler_dh_auditor_integrity".
 *
 * @see IntegrityScheduleTest
 */
final class IntegritySchedule implements ScheduleProviderInterface
{
    public const string NAME = 'dh_auditor_integrity';

    private ?Schedule $schedule = null;

    public function __construct(
        private readonly ?string $sealCronExpression,
        private readonly ?string $verifyCronExpression = null,
    ) {}

    public function getSchedule(): Schedule
    {
        if ($this->schedule instanceof Schedule) {
            return $this->schedule;
        }

        $schedule = new Schedule();
        if (null !== $this->sealCronExpression) {
            $schedule->add(RecurringMessage::cron($this->sealCronExpression, new SealAuditLogsMessage()));
        }

        if (null !== $this->verifyCronExpression) {
            $schedule->add(RecurringMessage::cron($this->verifyCronExpression, new VerifyAuditLogsMessage()));
        }

        return $this->schedule = $schedule;
    }
}
