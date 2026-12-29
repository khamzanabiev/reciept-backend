<?php

namespace App\Services\Pos;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Document storage for the POS domain.
 *
 * Every collection is a list of JSON objects decoded as stdClass, so domain
 * code mutates them in place the way the frontend mock does. save() writes
 * back only the items whose JSON changed, inserts new ones and deletes the
 * removed ones.
 */
class PosDb
{
    /**
     * Collections stored in their own tables instead of api_records.
     *
     * @var array<string, array{table: string, kind?: string}>
     */
    private const TABLES = [
        'orders' => ['table' => 'api_orders'],
        'notices' => ['table' => 'api_notices'],
        'shifts' => ['table' => 'api_shifts', 'kind' => 'general'],
        'cashShifts' => ['table' => 'api_shifts', 'kind' => 'cash'],
    ];

    /**
     * Item key for collections whose items have no "id".
     *
     * @var array<string, string>
     */
    private const KEYS = [
        'recipes' => 'dishId',
    ];

    /** @var array<string, list<stdClass>> */
    private array $items = [];

    /** @var array<string, array<string, array{row: int, json: string}>> */
    private array $original = [];

    private ?stdClass $meta = null;

    private ?int $metaRow = null;

    private string $metaJson = '';

    /**
     * @return list<stdClass>
     */
    public function all(string $name): array
    {
        $this->load($name);

        return $this->items[$name];
    }

    public function find(string $name, int|string|null $id): ?stdClass
    {
        if ($id === null) {
            return null;
        }
        $key = self::KEYS[$name] ?? 'id';
        foreach ($this->all($name) as $item) {
            if (isset($item->{$key}) && (string) $item->{$key} === (string) $id) {
                return $item;
            }
        }

        return null;
    }

    public function add(string $name, stdClass $item): stdClass
    {
        $this->load($name);
        $this->items[$name][] = $item;

        return $item;
    }

    public function remove(string $name, stdClass $item): void
    {
        $this->load($name);
        $this->items[$name] = array_values(array_filter(
            $this->items[$name],
            fn (stdClass $entry): bool => $entry !== $item,
        ));
    }

    /**
     * @param  list<stdClass>  $items
     */
    public function replace(string $name, array $items): void
    {
        $this->load($name);
        $this->items[$name] = array_values($items);
    }

    /**
     * Next value of a named counter, starting from the given value.
     */
    public function next(string $counter, int $start = 1): int
    {
        $meta = $this->meta();
        $value = (int) ($meta->counters->{$counter} ?? $start);
        $meta->counters->{$counter} = $value + 1;

        return $value;
    }

    /**
     * Shared, non-list state: counters, package send times, kitchen bumps.
     */
    public function meta(): stdClass
    {
        if ($this->meta === null) {
            $row = DB::table('api_records')->where('kind', 'meta')->first();
            if ($row) {
                $this->metaRow = (int) $row->id;
                $this->meta = json_decode($row->data);
                $this->metaJson = self::encode($this->meta);
            } else {
                $this->meta = (object) [];
            }
            $this->meta->counters ??= (object) [];
            $this->meta->sentAt ??= (object) [];
            $this->meta->bumps ??= [];
        }

        return $this->meta;
    }

    public function isSeeded(): bool
    {
        return DB::table('api_records')->where('kind', 'meta')->exists();
    }

    public function save(): void
    {
        foreach (array_keys($this->items) as $name) {
            $this->saveCollection($name);
        }
        if ($this->meta !== null) {
            $json = self::encode($this->meta);
            if ($this->metaRow === null) {
                $this->metaRow = (int) DB::table('api_records')->insertGetId([
                    'kind' => 'meta', 'data' => $json, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ($json !== $this->metaJson) {
                DB::table('api_records')->where('id', $this->metaRow)->update(['data' => $json, 'updated_at' => now()]);
            }
            $this->metaJson = $json;
        }
    }

    /**
     * Forget everything loaded, so the next read sees the database again.
     */
    public function reset(): void
    {
        $this->items = [];
        $this->original = [];
        $this->meta = null;
        $this->metaRow = null;
        $this->metaJson = '';
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * Deep copy of a decoded JSON value.
     */
    public static function copy(mixed $value): mixed
    {
        return json_decode(self::encode($value));
    }

    private function load(string $name): void
    {
        if (isset($this->items[$name])) {
            return;
        }
        $this->items[$name] = [];
        $this->original[$name] = [];
        foreach ($this->query($name)->orderBy('id')->get() as $row) {
            $item = json_decode($row->data);
            if (! $item instanceof stdClass) {
                continue;
            }
            $this->items[$name][] = $item;
            // MySQL normalizes JSON (key order, spacing), so compare against our own encoding.
            $this->original[$name][$this->keyOf($name, $item)] = ['row' => (int) $row->id, 'json' => self::encode($item)];
        }
    }

    private function query(string $name): Builder
    {
        $table = self::TABLES[$name] ?? null;
        if ($table === null) {
            return DB::table('api_records')->where('kind', $name);
        }
        $query = DB::table($table['table']);
        if (isset($table['kind'])) {
            $query->where('kind', $table['kind']);
        }

        return $query;
    }

    private function keyOf(string $name, stdClass $item): string
    {
        $key = self::KEYS[$name] ?? 'id';

        return (string) ($item->{$key} ?? '');
    }

    private function saveCollection(string $name): void
    {
        $table = self::TABLES[$name] ?? null;
        $seen = [];
        foreach ($this->items[$name] as $item) {
            $key = $this->keyOf($name, $item);
            $seen[$key] = true;
            $json = self::encode($item);
            $before = $this->original[$name][$key] ?? null;
            if ($before !== null && $before['json'] === $json) {
                continue;
            }
            $columns = ['data' => $json, 'updated_at' => now()];
            if ($table !== null && $table['table'] !== 'api_notices') {
                $columns['status'] = (string) ($item->status ?? 'open');
            }
            if ($before !== null) {
                DB::table($table['table'] ?? 'api_records')->where('id', $before['row'])->update($columns);
                $this->original[$name][$key] = ['row' => $before['row'], 'json' => $json];

                continue;
            }
            $columns['created_at'] = now();
            if ($table === null) {
                $columns['kind'] = $name;
            } elseif (isset($table['kind'])) {
                $columns['kind'] = $table['kind'];
            } else {
                $columns['id'] = (int) $item->id;
            }
            $row = (int) DB::table($table['table'] ?? 'api_records')->insertGetId($columns);
            $this->original[$name][$key] = ['row' => $row, 'json' => $json];
        }
        foreach ($this->original[$name] as $key => $before) {
            if (! isset($seen[$key])) {
                DB::table($table['table'] ?? 'api_records')->where('id', $before['row'])->delete();
                unset($this->original[$name][$key]);
            }
        }
    }
}
