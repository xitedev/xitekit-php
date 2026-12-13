<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/**
 * One provider on a `profile.social` form (D215). A linked provider offers at most `unlink` and
 * may show `account` (display text only: never the subject id, a URL or a token) and
 * `linkedAt`; an unlinked one offers at most `link`. An action the policy forbids is absent.
 */
final class SocialProvider
{
    private ?string $account = null;

    private ?string $linkedAt = null;

    /** @param list<SocialAction> $actions */
    private function __construct(
        public readonly string $id,
        private readonly string $label,
        public readonly SocialStatus $status,
        private readonly array $actions,
    ) {}

    public static function linked(string $id, string $label, bool $mayUnlink): self
    {
        return self::of($id, $label, SocialStatus::Linked, $mayUnlink ? [SocialAction::Unlink] : []);
    }

    public static function unlinked(string $id, string $label, bool $mayLink): self
    {
        return self::of($id, $label, SocialStatus::Unlinked, $mayLink ? [SocialAction::Link] : []);
    }

    public function account(string $account): self
    {
        $this->requireLinked('account');
        if (! Social::isDisplayAccount($account)) {
            throw new InvalidArgumentException("provider `{$this->id}`: `account` is display text of 1 to 128 characters, never the subject id, a URL or a token (D215)");
        }
        $this->account = $account;

        return $this;
    }

    public function linkedAt(string|\DateTimeInterface $instant): self
    {
        $this->requireLinked('linkedAt');
        $this->linkedAt = Check::instant($instant, 'linkedAt');

        return $this;
    }

    public function offers(SocialAction $action): bool
    {
        return in_array($action, $this->actions, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'label' => $this->label,
            'status' => $this->status->value,
            'account' => $this->account,
            'linkedAt' => $this->linkedAt,
            'actions' => array_map(static fn (SocialAction $action): string => $action->value, $this->actions),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @param list<SocialAction> $actions */
    private static function of(string $id, string $label, SocialStatus $status, array $actions): self
    {
        if (! Social::isProviderId($id)) {
            throw new InvalidArgumentException("provider id `{$id}` is not `^[a-z][a-z0-9-]{0,31}$` (D215)");
        }
        if (! Social::isLabel($label)) {
            throw new InvalidArgumentException('a provider label is 1 to 80 characters and not blank (D215)');
        }

        return new self($id, $label, $status, $actions);
    }

    private function requireLinked(string $key): void
    {
        if ($this->status !== SocialStatus::Linked) {
            throw new InvalidArgumentException("provider `{$this->id}`: an unlinked provider has no `{$key}` (D215)");
        }
    }
}
