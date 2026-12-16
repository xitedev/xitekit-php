<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

use InvalidArgumentException;

/**
 * The limits of the phone flows. The defaults are D109's: codes of 6 digits (8 for a reset)
 * valid for 10 minutes with 3 tries, 10 failed codes per number per 15 minutes (each further
 * lock twice as long, at most an hour), one code per number a minute and 5 in any 24 hours, 3
 * numbers per guest session. The prefix and global budgets depend on the traffic: set them.
 */
final readonly class OtpLimits
{
    public function __construct(
        public int $codeSeconds = 600,
        public int $digits = 6,
        public int $resetDigits = 8,
        public int $triesPerCode = 3,
        public int $numberFailures = 10,
        public int $numberWindowSeconds = 900,
        public int $numberLockMaxSeconds = 3600,
        public int $prefixLength = 6,
        public int $prefixFailures = 200,
        public int $globalFailures = 2000,
        public int $sendIntervalSeconds = 60,
        public int $sendsPerDay = 5,
        public int $prefixSends = 200,
        public int $globalSends = 2000,
        public int $numbersPerSession = 3,
        public int $requestsPerClient = 30,
    ) {
        if (! $this->withinD109()) {
            throw new InvalidArgumentException('OtpLimits: these limits break D109');
        }
    }

    /** Whether the limits keep D109's MUSTs (6+ digits, 10 minutes at most, 3 tries at most, budgets). */
    public function withinD109(): bool
    {
        return $this->codeSeconds > 0 && $this->codeSeconds <= 600
            && $this->digits >= 6 && $this->digits <= 12
            && $this->resetDigits >= 8 && $this->resetDigits <= 12
            && $this->triesPerCode >= 1 && $this->triesPerCode <= 3
            && $this->numberFailures >= 1 && $this->numberWindowSeconds > 0 && $this->numberLockMaxSeconds >= $this->numberWindowSeconds
            && $this->prefixLength >= 2 && $this->prefixLength <= 8 && $this->prefixFailures >= 1 && $this->globalFailures >= 1
            && $this->sendIntervalSeconds >= 1 && $this->sendsPerDay >= 1
            && $this->prefixSends >= 1 && $this->globalSends >= 1
            && $this->numbersPerSession >= 1 && $this->requestsPerClient >= 1;
    }
}
