<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Spatie;

use Attribute;
use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/**
 * The change-log declaration of a model that uses {@see HasChangeLog} (D249 item 1):
 *
 *     #[ChangeLogged(subject: 'product', secret: ['vault_code'], json: ['settings'], scope: ['team_id'])]
 *     final class Product extends Model { use HasChangeLog; }
 *
 * `subject` is the morph name, registered in `Relation::morphMap()` (never a class name, so
 * PHP and Rust applications read each other's rows). `secret` adds secret attributes to those
 * secret by name, `$hidden` or an encrypted cast; `json` names non-scalar attributes logged as
 * canonical JSON without secret members; `ignore` leaves attributes out beyond `created_at`
 * and `updated_at`; `scope` names the attributes written into `properties.xitekit.scope`.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ChangeLogged
{
    /**
     * @param  list<string>  $secret
     * @param  list<string>  $json
     * @param  list<string>  $ignore
     * @param  list<string>  $scope
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $subject,
        public array $secret = [],
        public array $json = [],
        public array $ignore = [],
        public array $scope = [],
    ) {
        Check::name($subject, 'change-log subject (a morph name, never a class name)');
        foreach ([...$secret, ...$json, ...$ignore, ...$scope] as $name) {
            Check::name($name, 'change-log attribute');
        }
    }
}
