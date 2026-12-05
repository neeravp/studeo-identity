<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class UserKey
{
    public static function model(): Model
    {
        $class = self::resolveModelClass();

        if (! self::isValidModelClass($class)) {
            throw new InvalidArgumentException(
                "Configured user model [{$class}] is invalid or missing; configure identity.user_model with a valid Eloquent model class"
            );
        }

        /** @var class-string<Model> $class */
        return new $class;
    }

    public static function foreignColumn(Blueprint $table, string $column = 'user_id', bool $cascade = true, ?string $indexName = null): ForeignKeyDefinition
    {
        $model = self::model();
        $foreign = self::createForeignKeyColumn($table, $column, $model, $indexName);

        if ($cascade) {
            $foreign->cascadeOnDelete();
        }

        return $foreign;
    }

    public static function acceptsKey(string $value): bool
    {
        $model = self::model();

        return match (self::resolveKeyType($model)) {
            'int' => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false,
            'uuid' => Str::isUuid($value),
            'ulid' => Str::isUlid($value),
            default => false,
        };
    }

    public static function find(string $value): ?Model
    {
        if (! self::acceptsKey($value)) {
            return null;
        }

        return self::model()->newQuery()->find($value);
    }

    public static function findOrFail(string $value): Model
    {
        return self::find($value) ?? throw new ModelNotFoundException;
    }

    private static function resolveModelClass(): ?string
    {
        $configured = config('identity.user_model');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return self::resolveDefaultProviderModel();
    }

    private static function resolveDefaultProviderModel(): ?string
    {
        $guard = config('auth.defaults.guard');
        if (! is_string($guard) || $guard === '') {
            return null;
        }

        $provider = config("auth.guards.{$guard}.provider");
        if (! is_string($provider) || $provider === '') {
            return null;
        }

        $model = config("auth.providers.{$provider}.model");
        if (! is_string($model) || $model === '') {
            return null;
        }

        return $model;
    }

    private static function isValidModelClass(?string $class): bool
    {
        if ($class === null || ! class_exists($class)) {
            return false;
        }

        return is_subclass_of($class, Model::class);
    }

    private static function createForeignKeyColumn(Blueprint $table, string $column, Model $model, ?string $indexName): ForeignKeyDefinition
    {
        return match (self::resolveKeyType($model)) {
            'int' => $table->foreignId($column)->constrained($model->getTable(), $model->getKeyName(), $indexName),
            'uuid' => $table->foreignUuid($column)->constrained($model->getTable(), $model->getKeyName(), $indexName),
            'ulid' => $table->foreignUlid($column)->constrained($model->getTable(), $model->getKeyName(), $indexName),
            default => throw new InvalidArgumentException('unsupported user key type, use an integer, UUID or ULID key'),
        };
    }

    private static function resolveKeyType(Model $model): ?string
    {
        $uses = class_uses_recursive($model);

        if (self::isIncrementingIntegerKey($model)) {
            return 'int';
        }

        if (in_array(HasUuids::class, $uses, true)) {
            return 'uuid';
        }

        if (in_array(HasUlids::class, $uses, true)) {
            return 'ulid';
        }

        return null;
    }

    private static function isIncrementingIntegerKey(Model $model): bool
    {
        return $model->getIncrementing() && $model->getKeyType() === 'int';
    }
}
