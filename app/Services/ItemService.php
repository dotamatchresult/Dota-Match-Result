<?php

namespace App\Services;

use App\Models\Item;
use App\Services\OpenDota\OpenDotaClient;
use App\Support\SafeLog;

class ItemService
{
    /**
     * Get item display name by item ID
     */
    public function getItemName(int $itemId): string
    {
        $item = Item::where('item_id', $itemId)->first();

        if ($item) {
            return $item->dname ?? $item->name;
        }

        SafeLog::warning('Unknown item ID', ['item_id' => $itemId]);

        return "Item #{$itemId}";
    }

    /**
     * Sync items from OpenDota API
     */
    public function syncItems(): bool
    {
        $result = app(OpenDotaClient::class)->get('/api/constants/items');

        if (! $result->ok()) {
            SafeLog::error('Failed to fetch items from OpenDota API', [
                'outcome' => $result->outcome,
                'status' => $result->status,
            ]);

            return false;
        }

        $items = $result->data;

        if (empty($items) || ! is_array($items)) {
            SafeLog::error('No items returned from OpenDota API');

            return false;
        }

        $error = null;

        try {
            foreach ($items as $key => $item) {
                if (empty($item['id'])) {
                    continue;
                }

                Item::updateOrCreate(
                    ['item_id' => $item['id']],
                    [
                        'name' => $key,
                        'dname' => $item['dname'] ?? null,
                        'cost' => isset($item['cost']) ? (int) $item['cost'] : null,
                        'img' => $item['img'] ?? null,
                    ]
                );
            }

        } catch (\Throwable $e) {
            $error = SafeLog::sanitize($e->getMessage());
        }

        if ($error !== null) {
            SafeLog::error('Failed to sync items', ['error' => $error]);

            return false;
        }

        SafeLog::info('Items synced successfully', ['count' => count($items)]);

        return true;
    }
}
