<?php
declare(strict_types=1);

namespace App\Services\Connectors;

interface SourceConnectorInterface
{
    public function code(): string;

    /**
     * Fetch normalized raw listings for a configured source record.
     * @return array{listings: array<int, array>, mode: string, rate_limit_remaining: ?int, warnings: array<int, string>}
     */
    public function fetchListings(array $source, array $searchTerms): array;
}
