<?php


/*
 * Copyright (c) 2024 Jan Böhmer
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */

namespace Jbtronics\SettingsBundle\Metadata;

use Jbtronics\SettingsBundle\Storage\StorageAdapterInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * This class represents the metadata (structure) of a settings class
 * @template T of object
 */
class SettingsMetadata
{
    /**
     * @var ParameterMetadata[]
     * @phpstan-var array<string, ParameterMetadata>
     */
    private readonly array $parametersByPropertyNames;

    /**
     * @var ParameterMetadata[]
     * @phpstan-var array<string, ParameterMetadata>
     */
    private readonly array $parametersByName;

    /**
     * @var ParameterMetadata[][]
     * @phpstan-var array<string, array<string, ParameterMetadata>>
     */
    private readonly array $parametersByGroups;

    /**
     * @var EmbeddedSettingsMetadata[]
     * @phpstan-var array<string, EmbeddedSettingsMetadata>
     */
    private readonly array $embeddedsByPropertyNames;

    /**
     * @var EmbeddedSettingsMetadata[][]
     * @phpstan-var array<string, array<EmbeddedSettingsMetadata>>
     */
    private readonly array $embeddedsByGroups;

    /**
     * @var ParameterMetadata[][]
     * @phpstan-var array<string, array<string, ParameterMetadata>>
     */
    private readonly array $parametersWithEnvVars;

    /**
     * @var string[] A list of environment variables, which affect the caching of this settings class.
     * These are all env vars, which overwrite parameters which overwrite stored values.
     */
    private readonly array $cacheAffectingEnvVars;

    /**
     * @var string A hash of the schema (class, version, parameter properties with their types, and embeddings) of this
     * settings class. It changes whenever the shape of the stored/cached data changes.
     */
    private readonly string $schemaHash;

    /**
     * Create a new settings metadata instance
     * @param  string  $className  The class name of the settings class.
     * @phpstan-param  class-string<T> $className
     * @param  ParameterMetadata[]  $parameterMetadata  The parameter metadata of the settings class.
     * @param  string  $storageAdapter  The storage adapter, which should be used to store the settings of this class.
     * @phpstan-param class-string<StorageAdapterInterface> $storageAdapter
     * @param  string  $name  The (short) name of the settings class.
     * @param  string[]  $defaultGroups  The default groups, which the parameters of this settings class should belong too, if they are not explicitly set.
     * @param  int|null  $version  The current version of the settings class. Null, if the settings should not be versioned. If set, you have to set a migrator service too.
     * @param  string|null  $migrationService  The service id of the migration service, which should be used to migrate the settings from one version to another.
     * @param  array  $storageAdapterOptions  An array of options, which should be passed to the storage adapter.
     * @param  EmbeddedSettingsMetadata[]  $embeddedMetadata  The embedded metadata of the settings class.
     * @param  bool  $dependencyInjectable  If true, the settings class can be injected as a dependency by symfony's service container.
     * @param  string|TranslatableInterface|null  $label  A user-friendly label for this settings class, which is shown in the UI.
     * @param  string|TranslatableInterface|null  $description  A small description for this settings class, which is shown in the UI.
     * @param  bool  $cacheable  If true, the settings class is cacheable (and will be cached if possible). If false, the class will never be cached.
     */
    public function __construct(
        private readonly string $className,
        array $parameterMetadata,
        private readonly string $storageAdapter,
        private readonly string $name,
        private readonly ?array $defaultGroups = null,
        private readonly ?int $version = null,
        private readonly ?string $migrationService = null,
        private readonly array $storageAdapterOptions = [],
        array $embeddedMetadata = [],
        private readonly bool $dependencyInjectable = true,
        private readonly string|TranslatableInterface|null $label = null,
        private readonly string|TranslatableInterface|null $description = null,
        private readonly bool $cacheable = false,
    ) {
        //Ensure that the migrator service is set, if the version is set
        if ($this->version !== null && $this->migrationService === null) {
            throw new \LogicException(sprintf('The migration service must be set, if you want to use versioning on settings class "%s"',
                $this->className));
        }

        //Sort the parameters by their property names and names
        $byName = [];
        $byPropertyName = [];
        $byGroups = [];

        foreach ($parameterMetadata as $parameterMetadatum) {
            //Otherwise one of the parameters would be silently ignored and never be saved
            if (isset($byName[$parameterMetadatum->getName()])) {
                throw new \LogicException(sprintf('The parameter name "%s" is used by multiple properties ("%s" and "%s") in the settings class "%s". The name of each parameter must be unique!',
                    $parameterMetadatum->getName(), $byName[$parameterMetadatum->getName()]->getPropertyName(), $parameterMetadatum->getPropertyName(), $this->className));
            }

            $byName[$parameterMetadatum->getName()] = $parameterMetadatum;
            $byPropertyName[$parameterMetadatum->getPropertyName()] = $parameterMetadatum;

            //Add the parameter to the groups it belongs to
            foreach ($parameterMetadatum->getGroups() as $group) {
                $byGroups[$group][$parameterMetadatum->getName()] = $parameterMetadatum;
            }
        }

        $this->parametersByName = $byName;
        $this->parametersByPropertyNames = $byPropertyName;
        $this->parametersByGroups = $byGroups;

        //Sort the embeds by their property names and groups
        $embedsByPropertyName = [];
        $embedsByGroups = [];

        foreach ($embeddedMetadata as $embedMetadatum) {
            $embedsByPropertyName[$embedMetadatum->getPropertyName()] = $embedMetadatum;

            foreach ($embedMetadatum->getGroups() as $group) {
                $embedsByGroups[$group][$embedMetadatum->getPropertyName()] = $embedMetadatum;
            }
        }

        $this->embeddedsByPropertyNames = $embedsByPropertyName;
        $this->embeddedsByGroups = $embedsByGroups;

        //Sort all parameters, which have an envvar defined by their mode
        $parametersWithEnvVars = [];
        foreach ($parameterMetadata as $parameterMetadatum) {
            //Skip if the parameter has no envvar defined
            if (!$parameterMetadatum->getEnvVar()) {
                continue;
            }

            $mode = $parameterMetadatum->getEnvVarMode();
            $parametersWithEnvVars[$mode->name][$parameterMetadatum->getName()] = $parameterMetadatum;
        }
        $this->parametersWithEnvVars = $parametersWithEnvVars;

        //The env var definition can contain Symfony env var processors (e.g. "bool:FOO" or "default:fallback:FOO"),
        //the name of the actual env var is always the last part after the last colon
        $cacheAffectingEnvVars = array_map(
            static function (ParameterMetadata $param): string {
                $envVar = (string) $param->getEnvVar();
                $pos = strrpos($envVar, ':');
                return $pos === false ? $envVar : substr($envVar, $pos + 1);
            },
            array_merge($this->parametersWithEnvVars[EnvVarMode::OVERWRITE->name] ?? [], $this->parametersWithEnvVars[EnvVarMode::OVERWRITE_PERSIST->name] ?? [])
        );
        //Ensure that the list is distinct
        $this->cacheAffectingEnvVars = array_values(array_unique($cacheAffectingEnvVars));

        //This has to be done at the end, because it uses the parameters and embeds to compute the hash
        $this->schemaHash = $this->computeSchemaHash();
    }

    /**
     * Computes a hash of everything that shapes the data representation of the settings class: its version and
     * the name, parameter type and PHP type of each parameter property.
     * The order of the parameters does not affect the hash.
     * @return string
     * @throws \JsonException
     */
    private function computeSchemaHash(): string
    {
        $parameters = [];
        foreach ($this->parametersByPropertyNames as $propertyName => $parameter) {
            $parameters[$propertyName] = [$parameter->getType(), $parameter->isNullable(), (string) ($parameter->getPHPType() ?? '?')];
        }
        //The order of the parameters does not affect the data
        ksort($parameters);

        $embeddeds = [];
        foreach ($this->embeddedsByPropertyNames as $propertyName => $embed)
        {
            $embeddeds[$propertyName] = [
                'target' => $embed->getTargetClass()
            ];
        }

        return hash('xxh3', json_encode([
            'class' => $this->className,
            'version' => $this->version,
            'parameters' => $parameters,
            'embeddeds' => $embeddeds
        ], JSON_THROW_ON_ERROR));
    }


    /**
     * Returns the class name of the configuration class, which is managed by this metadata.
     * @return string
     * @phpstan-return class-string<T>
     */
    public function getClassName(): string
    {
        return $this->className;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the storage key, which is used to store the settings of this class.
     * @return string
     */
    public function getStorageKey(): string
    {
        return $this->getName();
    }

    /**
     * Returns the service id of the storage adapter, which should be used to store the settings of this class.
     * @return string
     * @phpstan-return class-string<StorageAdapterInterface> $className
     */
    public function getStorageAdapter(): string
    {
        return $this->storageAdapter;
    }

    /**
     * Retrieve all parameter metadata of this settings class in the form of an associative array, where the key is the
     * parameter name (not necessarily the property name) and the value is the parameter metadata.
     * @return array<string, ParameterMetadata>
     */
    public function getParameters(): array
    {
        return $this->parametersByName;
    }

    /**
     * Retrieve the parameter metadata of the parameter with the given name (not necessarily the property name)
     * @param  string  $name
     * @return ParameterMetadata
     */
    public function getParameter(string $name): ParameterMetadata
    {
        return $this->parametersByName[$name] ?? throw new \InvalidArgumentException(sprintf('The parameter "%s" does not exist in the settings class "%s"',
            $name, $this->className));
    }

    /**
     * Check if a parameter with the given name (not necessarily the property name) exists in this settings class.
     * @param  string  $name
     * @return bool
     */
    public function hasParameter(string $name): bool
    {
        return isset($this->parametersByName[$name]);
    }

    /**
     * Retrieve the parameter metadata of the parameter with the given property name (not necessarily the name).
     * @param  string  $name
     * @return ParameterMetadata
     */
    public function getParameterByPropertyName(string $name): ParameterMetadata
    {
        return $this->parametersByPropertyNames[$name] ?? throw new \InvalidArgumentException(sprintf('The parameter with the property name "%s" does not exist in the settings class "%s"',
            $name, $this->className));
    }

    /**
     * Check if a parameter with the given property name (not necessarily the name) exists in this settings class.
     * @param  string  $name
     * @return bool
     */
    public function hasParameterWithPropertyName(string $name): bool
    {
        return isset($this->parametersByPropertyNames[$name]);
    }

    /**
     * Returns a list of all property names of the parameters in this settings class
     * @return string[]
     */
    public function getParameterPropertyNames(): array
    {
        return array_keys($this->parametersByPropertyNames);
    }

    /**
     * Returns a list of all parameter names (not necessarily the property names) of the parameters in this settings class
     * @return string[]|null
     */
    public function getDefaultGroups(): ?array
    {
        return $this->defaultGroups;
    }

    /**
     * Returns a list of all groups, which are defined on parameters in this settings class
     * @return string[]
     */
    public function getDefinedParameterGroups(): array
    {
        return array_keys($this->parametersByGroups);
    }

    /**
     * Returns a list of all parameters, which belong to the given group.
     * If the group does not exist, an empty array is returned.
     * @param  string  $group
     * @return ParameterMetadata[]
     */
    public function getParametersByGroup(string $group): array
    {
        return $this->parametersByGroups[$group] ?? [];
    }

    /**
     * Returns a list of all parameters, which belong to one of the given groups.
     * The keys of the returned array, are the parameter names (not necessarily the property names).
     * The list is distinct, so no parameter is returned twice.
     * @param  array  $group
     * @return ParameterMetadata[]
     * @phpstan-return array<string, ParameterMetadata>
     */
    public function getParametersWithOneOfGroups(array $group): array
    {
        $tmp = [];
        foreach ($group as $g) {
            $params = $this->getParametersByGroup($g);
            foreach ($params as $param) {
                $tmp[$param->getName()] = $param;
            }
        }

        return $tmp;
    }

    /**
     * Check if this settings class is version managed.
     * @return bool
     */
    public function isVersioned(): bool
    {
        return $this->version !== null;
    }

    /**
     * Returns the version of this settings class.
     * Returns null if the settings class is not versioned.
     * @return int|null
     */
    public function getVersion(): ?int
    {
        return $this->version;
    }

    /**
     * Returns the service id of the migrator service, which should be used to migrate the settings from one version to another.
     * @return string|null
     */
    public function getMigrationService(): ?string
    {
        return $this->migrationService;
    }

    /**
     * Returns the options, which should be passed to the storage adapter.
     * @return array
     */
    public function getStorageAdapterOptions(): array
    {
        return $this->storageAdapterOptions;
    }

    /**
     * Returns the embedded metadata of all embeddeds in this settings class in the form of an associative array,
     * where the key is the property name and the value is the embed metadata.
     * @return EmbeddedSettingsMetadata[]
     * @phpstan-return array<string, EmbeddedSettingsMetadata>
     */
    public function getEmbeddedSettings(): array
    {
        return $this->embeddedsByPropertyNames;
    }

    /**
     * Retrieve the embed metadata of the embed with the given property name.
     * @param  string  $name
     * @return EmbeddedSettingsMetadata
     */
    public function getEmbeddedSettingByPropertyName(string $name): EmbeddedSettingsMetadata
    {
        return $this->embeddedsByPropertyNames[$name] ?? throw new \InvalidArgumentException(sprintf('The embed with the property name "%s" does not exist in the settings class "%s"',
            $name, $this->className));
    }

    /**
     * Returns a list of all embed with the given group.
     * @param  string  $group
     * @return array
     */
    public function getEmbeddedSettingsByGroup(string $group): array
    {
        return $this->embeddedsByGroups[$group] ?? [];
    }

    /**
     * Returns a list of all embeds, which belong to one of the given groups.
     * @param  string[]  $group
     * @return array
     */
    public function getEmbeddedSettingsWithOneOfGroups(array $group): array
    {
        $tmp = [];
        foreach ($group as $g) {
            $embeds = $this->getEmbeddedSettingsByGroup($g);
            foreach ($embeds as $embed) {
                $tmp[$embed->getPropertyName()] = $embed;
            }
        }

        return $tmp;
    }

    /**
     * Returns a list of all parameters, which have an envvar defined.
     * If $mode is set, only the parameters with the given mode are returned.
     * If null is passed, all parameters with an envvar are returned, no matter which mode they have.
     * @param  EnvVarMode|EnvVarMode[]|null  $mode The mode of the envvar, which should be used to filter the parameters.
     * @return ParameterMetadata[]
     */
    public function getParametersWithEnvVar(EnvVarMode|array|null $mode = null): array
    {
        if ($mode === null) {
            return array_merge(...array_values($this->parametersWithEnvVars));

        }

        if (is_array($mode)) {
            return array_merge(...array_map(fn(EnvVarMode $m) => $this->parametersWithEnvVars[$m->name] ?? [], $mode));
        }

        // If a single mode is passed, return the parameters with that mode
        return $this->parametersWithEnvVars[$mode->name] ?? [];
    }

    /**
     * Returns a list of all environment variables, which affect the cached values of this settings class.
     * These are all env vars, which overwrite parameters which overwrite stored values.
     * Only the names of the env vars are returned, without any env var processors (e.g. "FOO" instead of "bool:FOO").
     * @return string[]
     */
    public function getCacheAffectingEnvVars(): array
    {
        return $this->cacheAffectingEnvVars;
    }

    /**
     * Returns a hash of the schema of this settings class (its version and the names and types of its parameters).
     * The hash changes, whenever the shape of the settings data changes, so it can be used to invalidate cached data.
     * @return string
     */
    public function getSchemaHash(): string
    {
        return $this->schemaHash;
    }

    /**
     * Returns true, if the settings class marked by this attribute can be injected as a dependency
     * by symfony's service container.
     * @return bool
     */
    public function canBeDependencyInjected(): bool
    {
        return $this->dependencyInjectable;
    }

    /**
     * Returns the user-friendly label for this settings class, which is shown in the UI.
     * @return string|TranslatableInterface|null
     */
    public function getLabel(): string|TranslatableInterface|null
    {
        return $this->label;
    }

    /**
     * Returns a small description for this settings class, which is shown in the UI.
     * @return string|TranslatableInterface|null
     */
    public function getDescription(): string|TranslatableInterface|null
    {
        return $this->description;
    }

    /**
     * Returns true, if the settings class is cacheable, false if class is not cacheable.
     * @return bool
     */
    public function isCacheable(): bool
    {
        return $this->cacheable;
    }
}