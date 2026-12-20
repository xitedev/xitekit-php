<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\McpLevel;

/** What the actor approved on the consent page, to turn into a pending grant and its code. */
final readonly class Approval
{
    public function __construct(
        public Owner $owner,
        public McpClient $client,
        public McpLevel $level,
        public string $resource,
        public string $redirectUri,
        public string $codeChallenge,
        public LevelDays $ceiling,
        public ?string $ip = null,
        public int $maxGrants = McpGrants::MAX_GRANTS,
    ) {}
}
