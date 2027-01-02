<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Integrity;

use DH\AuditorBundle\Integrity\IntegritySchedule;
use DH\AuditorBundle\Integrity\SealAuditLogsMessage;
use DH\AuditorBundle\Integrity\VerifyAuditLogsMessage;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

/**
 * @internal
 */
#[Small]
final class IntegrityScheduleTest extends TestCase
{
    public function testScheduleDispatchesTheSealMessageOnTheCronExpression(): void
    {
        $messages = new IntegritySchedule('0 * * * *', null)->getSchedule()->getRecurringMessages();

        $this->assertCount(1, $messages);
        $message = reset($messages);
        $this->assertInstanceOf(CronExpressionTrigger::class, $message->getTrigger());
        $this->assertSame('0 * * * *', (string) $message->getTrigger());

        $dispatched = iterator_to_array($message->getProvider()->getMessages(new MessageContext('name', 'id', $message->getTrigger(), new \DateTimeImmutable())));
        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(SealAuditLogsMessage::class, $dispatched[0]);
    }

    public function testScheduleDispatchesTheVerificationOnItsOwnCronExpression(): void
    {
        $messages = array_values(new IntegritySchedule('*/5 * * * *', '0 3 * * *')->getSchedule()->getRecurringMessages());

        $this->assertSame(['*/5 * * * *', '0 3 * * *'], \array_map(static fn (RecurringMessage $message): string => (string) $message->getTrigger(), $messages));
        $dispatched = iterator_to_array($messages[1]->getProvider()->getMessages(new MessageContext('name', 'id', $messages[1]->getTrigger(), new \DateTimeImmutable())));
        $this->assertInstanceOf(VerifyAuditLogsMessage::class, $dispatched[0]);

        $alone = array_values(new IntegritySchedule(null, '0 3 * * *')->getSchedule()->getRecurringMessages());
        $this->assertCount(1, $alone);
        $this->assertSame('0 3 * * *', (string) $alone[0]->getTrigger());
    }
}
