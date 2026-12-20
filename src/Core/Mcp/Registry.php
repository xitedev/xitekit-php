<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/**
 * The tools of an application, by name, and the decision for a call (D243 items 2 and 9): a
 * call reaches the tools whose permission the actor holds now, at or below the token's level
 * capped by the actor's cap. A tool above the token's level but within the cap answers a step
 * up (`403 insufficient_scope`); an unknown, unpermitted or above-cap tool answers as unknown.
 */
final class Registry
{
    /** @param array<string, Tool> $tools */
    private function __construct(private readonly array $tools) {}

    /**
     * The registry of `$tools`; an account-security tool is refused.
     *
     * @throws RegistryError
     */
    public static function of(Tool ...$tools): self
    {
        return self::allowing(array_values($tools), []);
    }

    /**
     * The registry of `$tools`, taking the account-security tools named in `$allowed` (each
     * two-step; the application opts in per tool, D243 item 9).
     *
     * @param  list<Tool>  $tools
     * @param  list<string>  $allowed
     *
     * @throws RegistryError
     */
    public static function allowing(array $tools, array $allowed): self
    {
        $map = [];
        foreach ($tools as $tool) {
            $name = $tool->name;
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) !== 1) {
                throw new RegistryError("MCP tool name `{$name}` is not snake_case");
            }
            $clash = $tool->clashes()[0] ?? null;
            if ($clash !== null) {
                throw new RegistryError("MCP tool `{$name}` has its own argument `{$clash}`, a guard's name");
            }
            if ($tool->isAccountSecurity()) {
                if (! in_array($name, $allowed, true)) {
                    throw new RegistryError("MCP tool `{$name}` is account security and the application did not allow it (D243 item 9)");
                }
                if ($tool->kind !== ToolKind::TwoStep) {
                    throw new RegistryError("account-security MCP tool `{$name}` must be two-step (D243 item 9)");
                }
            }
            if (isset($map[$name])) {
                throw new RegistryError("two MCP tools are named `{$name}`");
            }
            $map[$name] = $tool;
        }
        foreach ($allowed as $name) {
            if (! isset($map[$name]) || ! $map[$name]->isAccountSecurity()) {
                throw new RegistryError("`{$name}` is allowed as account security but no account-security tool has that name");
            }
        }
        ksort($map, SORT_STRING);

        return new self($map);
    }

    /** @return list<Tool> every tool, by name */
    public function all(): array
    {
        return array_values($this->tools);
    }

    public function find(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /** @return list<Tool> the tools `$caller` lists, by name: permitted, within the cap and the token's level */
    public function listed(Caller $caller): array
    {
        return array_values(array_filter($this->tools, static fn (Tool $tool): bool => $caller->reaches($tool) && $tool->kind->level()->atMost($caller->token)));
    }

    /**
     * The tool a call of `$name` by `$caller` runs.
     *
     * @throws StepUp when the token's level is too low for a tool the actor reaches
     * @throws ToolError unknown, for every other refusal
     */
    public function decide(Caller $caller, string $name): Tool
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null || ! $caller->reaches($tool)) {
            throw ToolError::unknownTool();
        }
        $needs = $tool->kind->level();
        if (! $needs->atMost($caller->token)) {
            throw new StepUp($needs);
        }

        return $tool;
    }

    /**
     * Decides and calls `$name` for `$caller` with the application's context.
     *
     * @throws StepUp
     * @throws ToolError
     */
    public function call(Caller $caller, string $name, mixed $ctx, mixed $args): Ran
    {
        return $this->decide($caller, $name)->call($ctx, $caller->principal, $caller->guards, $args);
    }
}
