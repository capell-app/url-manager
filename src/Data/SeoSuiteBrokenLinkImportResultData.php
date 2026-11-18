<?php

declare(strict_types=1);

namespace Capell\UrlManager\Data;

use Spatie\LaravelData\Data;

/**
 * What one SEO Checks broken-link import did: opportunities it created, broken
 * links whose URL was already tracked (left unchanged, so hit counts never grow),
 * links skipped because their URL could not be read as a path, links skipped
 * because they point at a site the actor may not manage, and whether the tracked
 * URL limit stopped it before every link was read.
 */
final class SeoSuiteBrokenLinkImportResultData extends Data
{
    public function __construct(
        public readonly int $created,
        public readonly int $alreadyTracked,
        public readonly bool $capacityReached,
        public readonly int $skippedInvalid = 0,
        public readonly int $skippedOtherSite = 0,
    ) {}
}
