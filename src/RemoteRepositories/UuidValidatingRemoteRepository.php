<?php

namespace NuiMarkets\LaravelSharedUtils\RemoteRepositories;

use Illuminate\Support\Facades\Log;

/**
 * Remote repository that validates UUIDs before making API calls.
 * Use this for repositories that expect UUID-format IDs (users, orders, organizations, etc.)
 * Use base RemoteRepository for repositories with non-UUID IDs (ports, containers, etc.)
 */
abstract class UuidValidatingRemoteRepository extends RemoteRepository
{
    /**
     * Override findByIds to validate UUIDs before making API calls
     *
     * @return \Illuminate\Support\Collection
     *
     * @throws \NuiMarkets\LaravelSharedUtils\Exceptions\RemoteServiceException
     */
    public function findByIds(array $ids = [])
    {
        // Filter invalid UUIDs to prevent RemoteServiceException
        $validIds = $this->filterValidUuids($ids);

        return parent::findByIds($validIds);
    }

    /**
     * Filter and validate UUIDs to prevent RemoteServiceException.
     *
     * A null or empty-string id means "no id", such as an optional relation that
     * is not set yet, so it is dropped without logging. A value that is present
     * but is not a UUID points at a caller bug, so it is dropped and logged as a
     * warning. The counts in that warning cover only the ids that were present.
     *
     * @param  array  $uuids  Array of UUIDs to validate
     * @return array Array of valid UUIDs only
     */
    protected function filterValidUuids(array $uuids): array
    {
        $presentIds = array_filter($uuids, static fn ($uuid) => $uuid !== null && $uuid !== '');

        $invalidUuids = [];
        $validUuids = array_filter($presentIds, function ($uuid) use (&$invalidUuids) {
            $isValid = is_string($uuid) &&
                       preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid) === 1;

            if (! $isValid) {
                $invalidUuids[] = $uuid;
            }

            return $isValid;
        });

        if (! empty($invalidUuids)) {
            $logData = [
                'repository' => get_class($this),
                'invalid_count' => count($invalidUuids),
                'total_count' => count($presentIds),
                'valid_count' => count($validUuids),
                'invalid_uuids' => $invalidUuids,
            ];

            Log::warning('Invalid UUIDs filtered from RemoteRepository query', $logData);
        }

        return $validUuids;
    }
}
