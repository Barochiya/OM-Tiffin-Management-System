<?php
declare(strict_types=1);
namespace OMT;

final class DailyEntryOrder {
    private const COLLECTION = 'dailyentryorder';
    private const ID = '000000000000000000000001';

    public function __construct(private readonly Store $store) {}

    public function active(): array {
        $order = $this->store->get(self::COLLECTION, self::ID);
        $active = $this->store->find('tiffins', fn($row) => ($row['status'] ?? 'Active') === 'Active');
        // Seed only legacy rows in the exact order previously returned by /tiffins.
        if (!$order) return sorted($active, ['createdAt'=>1]);
        $remaining = array_column($active, null, '_id');
        $rows = [];
        foreach ($order['ids'] as $id) {
            if (!isset($remaining[$id])) continue;
            $rows[] = $remaining[$id];
            unset($remaining[$id]);
        }
        return [...$rows, ...array_values($remaining)];
    }

    // Called inside the existing serialized customer write, after the status change.
    public function membershipChanged(string $id, bool $active): void {
        $this->store->prepareCollections([self::COLLECTION]);
        $order = $this->store->get(self::COLLECTION, self::ID);
        $ids = array_column($this->active(), '_id');
        $ids = array_values(array_diff($ids, [$id]));
        if ($active) $ids[] = $id;
        $this->store->put(self::COLLECTION, array_replace($order ?? ['_id'=>self::ID], ['ids'=>$ids]), !$order);
    }
}
