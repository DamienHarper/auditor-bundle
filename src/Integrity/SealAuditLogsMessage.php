<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

/**
 * Asks for the chained audit tables to be sealed with a signed checkpoint of their last entry.
 *
 * Dispatched periodically by IntegritySchedule when "providers.doctrine.integrity.checkpoint.schedule" is set.
 */
final readonly class SealAuditLogsMessage {}
