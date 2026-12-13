<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Validate;

/** Value of a `link` stat (`$defs/statLink`): a label and a same-origin target (D25). */
final readonly class StatLink
{
    private function __construct(public string $label, public string $href) {}

    /** @throws InvalidArgumentException */
    public static function of(string $label, string $href): self
    {
        if ($label === '' || ! Validate::plainText($label)) {
            throw new InvalidArgumentException('a link stat label is plain text, not empty');
        }

        return new self($label, Check::localHref($href));
    }

    /** @return array{label: string, href: string} */
    public function toArray(): array
    {
        return ['label' => $this->label, 'href' => $this->href];
    }
}
