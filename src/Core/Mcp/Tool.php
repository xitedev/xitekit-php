<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use Closure;
use JsonException;
use stdClass;
use Throwable;

/**
 * A tool of an application, called with the application's context (the actor, what a tool
 * runs with). Build it with {@see read()}, {@see write()}, {@see destructive()},
 * {@see twoStep()} or {@see whoami()} and put it in a {@see Registry}.
 *
 * - A read tool needs `mcp:read` and never writes.
 * - A write tool needs `mcp:write`; it takes `dry_run` (answer what would change, write
 *   nothing) and `idempotency_key` (16 to 64 visible ASCII characters: the same call replays its
 *   stored answer; the same key with other arguments is a `conflict`).
 * - A destructive tool needs `mcp:full`; an apply also needs `confirm: true` and a `reason` of
 *   10 to 500 characters for the audit log.
 * - A two-step tool is destructive, and an apply also needs the `confirm_token` its dry run
 *   answered: sealed, single use, 15 minutes, bound to the principal, the tool, the arguments
 *   and the preview; an apply previews again and refuses when the preview changed.
 *
 * A tool throws {@see ToolError} for an answer the agent may read; anything else it throws is
 * an internal error whose cause stays for the log.
 */
final class Tool
{
    public const int MIN_REASON_CHARS = 10;

    public const int MAX_REASON_CHARS = 500;

    private bool $openWorld = false;

    private bool $accountSecurity = false;

    /** @param Closure(mixed, array<string, mixed>, Mode): mixed $run */
    private function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly ToolKind $kind,
        public readonly ?string $permission,
        private readonly Args $args,
        private readonly Closure $run,
    ) {}

    /**
     * A read tool behind `$permission`, the permission the matching screen needs.
     *
     * @param  callable(mixed, array<string, mixed>): mixed  $run
     */
    public static function read(string $name, string $permission, string $description, Args $args, callable $run): self
    {
        $run = $run(...);

        return new self($name, $description, ToolKind::Read, $permission, $args, static fn (mixed $ctx, array $args, Mode $mode): mixed => $run($ctx, $args));
    }

    /**
     * A write tool behind `$permission`; `$run` gets {@see Mode::DryRun} or {@see Mode::Apply}.
     *
     * @param  callable(mixed, array<string, mixed>, Mode): mixed  $run
     */
    public static function write(string $name, string $permission, string $description, Args $args, callable $run): self
    {
        return new self($name, $description, ToolKind::Write, $permission, $args, $run(...));
    }

    /** @param callable(mixed, array<string, mixed>, Mode): mixed $run */
    public static function destructive(string $name, string $permission, string $description, Args $args, callable $run): self
    {
        return new self($name, $description, ToolKind::Destructive, $permission, $args, $run(...));
    }

    /**
     * A two-step destructive tool. Its dry run answers an object with `blockers`; an absent,
     * `null` or empty `blockers` gets a `confirm_token`.
     *
     * @param  callable(mixed, array<string, mixed>, Mode): mixed  $run
     */
    public static function twoStep(string $name, string $permission, string $description, Args $args, callable $run): self
    {
        return new self($name, $description, ToolKind::TwoStep, $permission, $args, $run(...));
    }

    /**
     * The one read tool any valid token reaches without a permission: who the actor is.
     *
     * @param  callable(mixed): mixed  $run
     */
    public static function whoami(string $name, string $description, callable $run): self
    {
        $run = $run(...);

        return new self($name, $description, ToolKind::Read, null, Args::none(), static fn (mixed $ctx, array $args, Mode $mode): mixed => $run($ctx));
    }

    /** The tool, marked as calling a service outside the application. */
    public function openWorld(): self
    {
        $tool = clone $this;
        $tool->openWorld = true;

        return $tool;
    }

    public function isOpenWorld(): bool
    {
        return $this->openWorld;
    }

    /**
     * Marks the tool as account security (D243 item 9): it creates or raises MCP tokens or
     * grants, or changes the actor's password, second factor, sign-in links or roles. A
     * registry refuses it unless the application allows it by name, as a two-step tool.
     */
    public function accountSecurity(): self
    {
        $tool = clone $this;
        $tool->accountSecurity = true;

        return $tool;
    }

    public function isAccountSecurity(): bool
    {
        return $this->accountSecurity;
    }

    /** @return list<string> the tool's own arguments named like a guard argument */
    public function clashes(): array
    {
        return array_values(array_intersect($this->args->names(), $this->kind->commonArgs()));
    }

    /** @return array<string, mixed> the JSON Schema of the arguments, the guards' included */
    public function inputSchema(): array
    {
        $schema = $this->args->schema();
        $properties = (array) $schema['properties'];
        foreach ($this->guardProperties() as $name => $property) {
            $properties[$name] = (object) $property;
        }
        $schema['properties'] = $properties === [] ? new stdClass : (object) $properties;

        return $schema;
    }

    /** @return array{readOnlyHint: bool, destructiveHint: bool, idempotentHint: bool, openWorldHint: bool} */
    public function annotations(): array
    {
        return [
            'readOnlyHint' => $this->kind === ToolKind::Read,
            'destructiveHint' => $this->kind === ToolKind::Destructive || $this->kind === ToolKind::TwoStep,
            'idempotentHint' => $this->kind === ToolKind::Read,
            'openWorldHint' => $this->openWorld,
        ];
    }

    /**
     * Calls the tool for `$caller`, with its guards. It decides again what {@see Registry::call()}
     * decides, so a tool handed out by {@see Registry::find()} never runs beyond the caller's
     * permission, cap or level. `$args` is the decoded `arguments` of the call: absent (null) or
     * an object.
     *
     * @throws StepUp
     * @throws ToolError
     */
    public function call(Caller $caller, mixed $ctx, mixed $args): Ran
    {
        if (! $caller->reaches($this)) {
            throw ToolError::unknownTool();
        }
        if (! $this->kind->level()->atMost($caller->token)) {
            throw new StepUp($this->kind->level());
        }
        $principal = $caller->principal;
        $guards = $caller->guards;
        if ($args === null) {
            $args = [];
        } elseif ($args instanceof stdClass) {
            $args = get_object_vars($args);
        } else {
            throw ToolError::invalid('arguments', 'Send an object.');
        }
        if ($this->kind === ToolKind::Read) {
            return new Ran($this->run($ctx, $this->args->parse($args), Mode::Apply));
        }
        $common = array_intersect_key($args, array_flip($this->kind->commonArgs()));
        $own = $this->args->parse(array_diff_key($args, $common));
        $write = WriteArgs::parse($common);
        $mode = $write->dryRun ? Mode::DryRun : Mode::Apply;
        if ($mode === Mode::Apply && $this->kind !== ToolKind::Write) {
            $write->confirmed($this->kind);
        }
        $principalKey = $principal->key();
        $argsSha256 = Redact::canonicalSha256((object) $own);
        $key = $mode === Mode::Apply ? $write->idempotencyKey : null;
        if ($key !== null) {
            $name = $this->name;
            $reserved = self::guarded(static fn (): Reserved => $guards->reserve($principalKey, $key, $name, $argsSha256));
            switch ($reserved->kind) {
                case ReservedKind::Fresh:
                    break;
                case ReservedKind::Replay:
                    return new Ran($reserved->answer, true);
                case ReservedKind::ReplayError:
                    throw $reserved->error ?? ToolError::internal();
                case ReservedKind::Running:
                    throw ToolError::of(ToolErrorCode::Conflict, 'A call with this idempotency key is still running; retry later.');
                case ReservedKind::Mismatch:
                    throw ToolError::of(ToolErrorCode::Conflict, 'This idempotency key was used with other arguments.');
            }
        }
        $reached = false;
        $value = null;
        $error = null;
        try {
            if ($this->kind === ToolKind::TwoStep) {
                $confirm = new Confirm($guards, $principalKey, $this->name, $argsSha256);
                $claims = $mode === Mode::Apply ? $confirm->open($write->confirmToken ?? '') : null;
                $preview = $this->run($ctx, $own, Mode::DryRun);
                if ($claims === null) {
                    return new Ran($confirm->mint($preview));
                }
                $confirm->spend($claims, $preview);
            }
            $reached = true;
            $value = $this->run($ctx, $own, $mode);
        } catch (ToolError $caught) {
            $error = $caught;
        } catch (Throwable $caught) {
            $error = ToolError::internal($caught);
        }
        if ($key !== null) {
            $outcome = match (true) {
                $error === null => Settle::answer($value),
                $reached && in_array($error->kind, [ToolErrorCode::UpstreamError, ToolErrorCode::Internal], true) => Settle::failed($error),
                default => Settle::free(),
            };
            try {
                $guards->settle($principalKey, $key, $outcome);
            } catch (Throwable $settleError) {
                // A write that happened answers as such; the key stays unsettled (never fresh again).
                if ($error !== null) {
                    throw $settleError instanceof ToolError ? $settleError : ToolError::internal($settleError);
                }
            }
        }
        if ($error !== null) {
            throw $error;
        }

        return new Ran($value);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $guard
     * @return T
     *
     * @throws ToolError
     */
    private static function guarded(Closure $guard): mixed
    {
        try {
            return $guard();
        } catch (ToolError $error) {
            throw $error;
        } catch (Throwable $error) {
            throw ToolError::internal($error);
        }
    }

    /**
     * The tool's answer, as decoded JSON (objects as `stdClass`).
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ToolError
     */
    private function run(mixed $ctx, array $args, Mode $mode): mixed
    {
        try {
            $answer = ($this->run)($ctx, $args, $mode);

            return json_decode(json_encode($answer, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
        } catch (ToolError $error) {
            throw $error;
        } catch (JsonException $error) {
            throw ToolError::internal($error);
        } catch (Throwable $error) {
            throw ToolError::internal($error);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function guardProperties(): array
    {
        if ($this->kind === ToolKind::Read) {
            return [];
        }
        $properties = [
            'dry_run' => ['type' => 'boolean', 'description' => 'Check the call and answer what would change, without writing.'],
            'idempotency_key' => ['type' => 'string', 'minLength' => 16, 'maxLength' => 64, 'pattern' => '^[!-~]+$', 'description' => 'Replays the stored answer of the same call within 24 hours.'],
        ];
        if ($this->kind === ToolKind::Write) {
            return $properties;
        }
        $properties['confirm'] = ['type' => 'boolean', 'description' => 'Must be true to apply.'];
        $properties['reason'] = ['type' => 'string', 'minLength' => self::MIN_REASON_CHARS, 'maxLength' => self::MAX_REASON_CHARS, 'description' => 'Why, for the audit log; needed to apply.'];
        if ($this->kind === ToolKind::TwoStep) {
            $properties['confirm_token'] = ['type' => 'string', 'description' => 'The confirm_token the dry run with the same arguments answered; needed to apply.'];
        }

        return $properties;
    }
}
