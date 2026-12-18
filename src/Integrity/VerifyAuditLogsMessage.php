<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

/**
 * Asks for the chains of the audit tables to be verified.
 *
 * Dispatched periodically by VerificationSchedule when "providers.doctrine.integrity.verify.schedule" is set.
 */
final readonly class VerifyAuditLogsMessage {}
