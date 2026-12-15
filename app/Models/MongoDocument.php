<?php

namespace App\Models;

use App\Support\MongoQueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Operation\FindOneAndUpdate;

/**
 * Base class for Eloquent documents stored in MongoDB.
 *
 * - Ids stay sequential integers (counters collection) so API contracts, route bindings and
 *   foreign-key-like references (`user_id`, `lesson_id`) keep their SQL-era shape.
 * - Serialised as `id` (never `_id`) for the same reason.
 * - A duplicate key (E11000) surfaces as the exception SQL raised, so existing
 *   `catch (QueryException)` idempotency handlers keep working.
 */
abstract class MongoDocument extends Model
{
    protected $connection = 'mongodb';

    protected $keyType = 'int';

    protected function performInsert(Builder $query)
    {
        if ($this->getKey() === null) {
            $this->setAttribute('_id', static::nextId($this->getTable()));
        }

        try {
            return parent::performInsert($query);
        } catch (BulkWriteException $e) {
            if ($e->getCode() !== 11000 && ! str_contains($e->getMessage(), 'E11000')) {
                throw $e;
            }

            throw new UniqueConstraintViolationException($this->getConnectionName(), 'insert '.$this->getTable(), [], $e);
        }
    }

    /** Atomic per-collection counter; gaps are fine (aborted transactions do not roll it back). */
    public static function nextId(string $collection): int
    {
        $doc = DB::connection('mongodb')->getCollection('counters')->findOneAndUpdate(
            ['_id' => $collection],
            ['$inc' => ['seq' => 1]],
            ['upsert' => true, 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER],
        );

        return (int) $doc['seq'];
    }

    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();
        if (array_key_exists('_id', $attributes)) {
            $attributes = ['id' => $attributes['_id']] + Arr::except($attributes, '_id');
        }

        return $attributes;
    }

    protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();

        return new MongoQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }

    protected function newRelatedInstance($class)
    {
        return tap(new $class, function ($instance) {
            if (! $instance->getConnectionName()) {
                $instance->setConnection($this->getConnectionName());
            }
        });
    }
}
