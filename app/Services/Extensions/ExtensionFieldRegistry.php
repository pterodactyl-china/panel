<?php

declare(strict_types=1);

namespace Pterodactyl\Services\Extensions;

use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Pterodactyl\Extensions\Attributes\ApplicationApi;
use Pterodactyl\Extensions\Fields;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/** The Fields classes extensions registered, keyed by model class and extension id. */
final class ExtensionFieldRegistry
{
    /** @var array<class-string<Model>, array<string, ExtensionFieldEntry>> */
    private array $fields = [];

    /**
     * @param  class-string<Model>  $model
     * @param  class-string  $fields
     */
    public function register(string $extension, string $model, string $fields, ExtensionRegistration $registration): void
    {
        throw_unless(in_array($model, ExtensionSettings::SCOPES, true), InvalidArgumentException::class, sprintf('扩展 "%s" 无法向 %s 添加字段：仅支持 users、servers、nodes、eggs、locations、mounts 和 database hosts。', $extension, $model));
        throw_unless(is_subclass_of($fields, Fields::class), InvalidArgumentException::class, sprintf('扩展 "%s" 为 %s 注册了 %s，但该类未继承 %s。', $extension, class_basename($model), $fields, Fields::class));
        throw_if(method_exists($fields, 'values') !== method_exists($fields, 'save'), InvalidArgumentException::class, sprintf('%s 必须同时实现 values() 和 save()，或两者都不实现，以便面板存储其值。', $fields));
        throw_if(isset($this->fields[$model][$extension]), InvalidArgumentException::class, sprintf('扩展 "%s" 为 %s 重复注册了字段。', $extension, class_basename($model)));
        $this->assertModelParameters($model, $fields);

        $this->fields[$model][$extension] = [
            'fields' => $fields,
            'registration' => $registration,
            'applicationApi' => (new ReflectionClass($fields))->getAttributes(ApplicationApi::class) !== [],
        ];
    }

    /**
     * The Fields classes of extensions whose provider booted, keyed by extension id. The
     * Application API only sees those marked #[ApplicationApi].
     *
     * @param  class-string<Model>  $model
     * @return array<string, class-string<Fields>>
     */
    public function for(string $model, bool $applicationApi = false): array
    {
        $fields = [];
        foreach ($this->fields[$model] ?? [] as $extension => $entry) {
            if ($entry['registration']->isActive() && (! $applicationApi || $entry['applicationApi'])) {
                $fields[$extension] = $entry['fields'];
            }
        }

        return $fields;
    }

    /** @return array<class-string<Model>, array<string, ExtensionFieldEntry>> */
    public function snapshot(): array
    {
        return $this->fields;
    }

    /** @param array<class-string<Model>, array<string, ExtensionFieldEntry>> $fields */
    public function restore(array $fields): void
    {
        $this->fields = $fields;
    }

    /**
     * A parameter typed with a model receives the model the fields belong to, and every
     * method but values() and save() also runs while that model is created, before it
     * exists. A parameter of another model class, or one that does not accept null in those
     * methods, would therefore get an empty model or fail: the author almost always wanted
     * the signed-in user, which `#[CurrentUser] User $admin` provides.
     *
     * @param  class-string<Model>  $model
     * @param  class-string  $fields
     */
    private function assertModelParameters(string $model, string $fields): void
    {
        foreach (['authorize', 'rules', 'attributes', 'messages', 'secrets', 'values', 'save'] as $method) {
            if (! method_exists($fields, $method)) {
                continue;
            }

            foreach ((new ReflectionMethod($fields, $method))->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (! $type instanceof ReflectionNamedType || ! is_a($type->getName(), Model::class, true) || $parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                    continue;
                }

                $name = sprintf('%s::%s() parameter $%s', class_basename($fields), $method, $parameter->getName());
                throw_unless(in_array($type->getName(), [$model, Model::class], true), InvalidArgumentException::class, sprintf('%s 会收到空的 %s：只会传入字段所属的 %s。登录用户请使用 #[CurrentUser] User。', $name, class_basename($type->getName()), class_basename($model)));
                throw_if(! in_array($method, ['values', 'save'], true) && ! $type->allowsNull(), InvalidArgumentException::class, sprintf('%s 在创建 %s 时为 null：请将其设为可空，或对登录用户使用 #[CurrentUser] User。', $name, class_basename($model)));
            }
        }
    }
}
