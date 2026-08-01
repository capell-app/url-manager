<?php

declare(strict_types=1);

namespace Capell\UrlManager\Actions;

use BackedEnum;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static string run(mixed $payload) */
final class BuildRedirectImportPayloadDigestAction
{
    use AsFake;
    use AsObject;

    public function handle(mixed $payload): string
    {
        $encodedPayload = json_encode(
            $this->canonicalize($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return hash('sha256', $encodedPayload);
    }

    private function canonicalize(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if (! is_array($value)) {
            throw_unless(
                is_scalar($value) || $value === null,
                InvalidArgumentException::class,
                __('capell-url-manager::validation.import_source_value_invalid'),
            );

            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        }

        ksort($value);

        $canonical = [];

        foreach ($value as $key => $item) {
            $canonical[(string) $key] = $this->canonicalize($item);
        }

        return $canonical;
    }
}
