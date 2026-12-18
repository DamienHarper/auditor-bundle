<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Integrity;

use DH\AuditorBundle\Integrity\IntegritySchedule;
use DH\AuditorBundle\Integrity\SealAuditLogsMessage;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

/**
 * @internal
 */
#[Small]
final class IntegrityScheduleTest extends TestCase
{
    public function testScheduleDispatchesTheSealMessageOnTheCronExpression(): void
    {
        $messages = new IntegritySchedule('0 * * * *')->getSchedule()->getRecurringMessages();

        $this->assertCount(1, $messages);
        $message = reset($messages);
        $this->assertInstanceOf(CronExpressionTrigger::class, $message->getTrigger());
        $this->assertSame('0 * * * *', (string) $message->getTrigger());

        $dispatched = iterator_to_array($message->getProvider()->getMessages(new MessageContext('name', 'id', $message->getTrigger(), new \DateTimeImmutable())));
        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(SealAuditLogsMessage::class, $dispatched[0]);
    }
}
