<?php

declare(strict_types=1);

namespace Capell\UrlManager\Data;

use Capell\UrlManager\Enums\RedirectMatchType;
use Capell\UrlManager\Enums\RedirectRuleStatus;
use Spatie\LaravelData\Data;

final class PlannedRedirectImportRowData extends Data
{
    public function __construct(
        public readonly int $rowNumber,
        public readonly string $sourceUrl,
        public readonly string $targetUrl,
        public readonly ?int $siteId = null,
        public readonly ?int $languageId = null,
        public readonly int $statusCode = 301,
        public readonly RedirectMatchType $matchType = RedirectMatchType::Exact,
        public readonly RedirectRuleStatus $status = RedirectRuleStatus::Active,
        public readonly int $priority = 0,
        public readonly bool $preserveQuery = true,
        public readonly ?string $notes = null,
        public readonly ?int $existingRuleId = null,
        public readonly ?string $existingRuleDigest = null,
    ) {}

    /**
     * @return array<string, bool|int|string|null>
     */
    public function digestPayload(): array
    {
        return [
            'row_number' => $this->rowNumber,
            'source_url' => $this->sourceUrl,
            'target_url' => $this->targetUrl,
            'site_id' => $this->siteId,
            'language_id' => $this->languageId,
            'status_code' => $this->statusCode,
            'match_type' => $this->matchType->value,
            'status' => $this->status->value,
            'priority' => $this->priority,
            'preserve_query' => $this->preserveQuery,
            'notes' => $this->notes,
            'existing_rule_id' => $this->existingRuleId,
            'existing_rule_digest' => $this->existingRuleDigest,
        ];
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    public function rulePayload(): array
    {
        $payload = $this->digestPayload();
        unset(
            $payload['row_number'],
            $payload['existing_rule_id'],
            $payload['existing_rule_digest'],
        );

        return $payload;
    }
}
