<?php
/*
 * This file is part of jbtronics/settings-bundle (https://github.com/jbtronics/settings-bundle).
 *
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

declare(strict_types=1);


namespace Jbtronics\SettingsBundle\Manager;

use Jbtronics\SettingsBundle\Helper\PropertyAccessHelper;
use Jbtronics\SettingsBundle\Metadata\SettingsMetadata;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @internal
 */
final class SettingsCache implements SettingsCacheInterface
{
    //The version in the prefix must be increased, if the format or the tags of the cache items change
    private const CACHE_KEY_PREFIX = 'jbtronics_settings_v2_';
    private const CACHE_TAG = 'jbtronics_settings_cached_data';
    private const CACHE_CLASS_TAG_PREFIX = 'jbtronics_settings_class_';

    /** @var \WeakMap<SettingsMetadata, string> */
    private readonly \WeakMap $configurationHashes;

    public function __construct(
        private readonly TagAwareAdapterInterface $cache,
        private readonly int $ttl = 0,
        private readonly bool $invalidateOnEnvChange = true,
    )
    {
        $this->configurationHashes = new \WeakMap();
    }

    public function hasData(SettingsMetadata $metadata): bool
    {
        return $this->cache->getItem($this->getCacheKey($metadata))->isHit();
    }

    public function applyData(SettingsMetadata $metadata, object $data): object
    {
        //Retrieve the cacheable data
        $cachedData = $this->getCacheItem($metadata)->get();
        if (!is_array($cachedData)) {
            if($cachedData === null) {
                throw new \RuntimeException('No data found in cache for ' . $metadata->getClassName());
            }

            throw new \RuntimeException('Invalid data found in cache for ' . $metadata->getClassName());
        }

        return $this->applyCacheableRepresentation($metadata, $data, $cachedData);
    }

    public function tryApplyData(SettingsMetadata $metadata, object $data): bool
    {
        $item = $this->getCacheItem($metadata);
        if (!$item->isHit()) {
            return false;
        }

        $cachedData = $item->get();
        if (!is_array($cachedData)) {
            throw new \RuntimeException('Invalid data found in cache for ' . $metadata->getClassName());
        }

        $this->applyCacheableRepresentation($metadata, $data, $cachedData);
        return true;
    }

    public function setData(SettingsMetadata $settings, object $value): void
    {
        $item = $this->getCacheItem($settings);
        $item->set($this->toCacheableRepresentation($settings, $value));
        $item->tag([self::CACHE_TAG, $this->getClassTag($settings)]);
        //Set the TTL if it is greater than 0
        if ($this->ttl > 0) {
            $item->expiresAfter($this->ttl);
        }
        $this->cache->save($item);
    }

    public function invalidateData(SettingsMetadata $settings): void
    {
        //There can be multiple cache items per settings class (one for each combination of env var values), and all of them
        //contain data from the storage. So we have to invalidate all of them, not only the one for the current env vars
        $this->cache->invalidateTags([$this->getClassTag($settings)]);
    }

    private function getClassTag(SettingsMetadata $settings): string
    {
        //Hash the class name, as backslashes are not allowed in cache tags
        return self::CACHE_CLASS_TAG_PREFIX . hash('xxh3', $settings->getClassName());
    }

    private function getCacheItem(SettingsMetadata $settings): ItemInterface
    {
        return $this->cache->getItem($this->getCacheKey($settings));
    }

    private function getEnvVarHash(SettingsMetadata $settings): string
    {
        //Only get the env vars that are relevant for the settings
        $relevantEnvVars = $settings->getCacheAffectingEnvVars();
        if (empty($relevantEnvVars)) {
            return 'noenv';
        }

        //Resolve the env vars the same way as Symfony's EnvVarProcessor does: $_ENV first, then $_SERVER and getenv().
        //Only checking $_ENV is not enough, as it is empty, if variables_order does not contain "E" (the default in production)
        $relevantEnvData = [];
        foreach ($relevantEnvVars as $envVar) {
            $relevantEnvData[$envVar] = $_ENV[$envVar]
                ?? (str_starts_with($envVar, 'HTTP_') ? null : ($_SERVER[$envVar] ?? null))
                ?? getenv($envVar);
        }

        return substr(hash("xxh3", json_encode($relevantEnvData, JSON_THROW_ON_ERROR)), 0, 8);
    }

    /**
     * Returns a hash of the configuration, which affects the values of the cached data (e.g. where the data is stored, or
     * the default values, which are used for parameters missing in the storage).
     */
    private function getConfigurationHash(SettingsMetadata $settings): string
    {
        if (isset($this->configurationHashes[$settings])) {
            return $this->configurationHashes[$settings];
        }

        $parameters = [];
        foreach ($settings->getParameters() as $parameter) {
            $property = PropertyAccessHelper::getAccessibleReflectionProperty($settings->getClassName(), $parameter->getPropertyName());

            $parameters[$parameter->getPropertyName()] = array_map($this->serializeForHash(...), [
                $parameter->getName(),
                $parameter->getOptions(),
                $parameter->getEnvVar(),
                $parameter->getEnvVarMode(),
                $parameter->getEnvVarMapper(),
                $property->hasDefaultValue() ? $property->getDefaultValue() : null,
            ]);
        }
        //The order of the parameters does not affect the data
        ksort($parameters);

        return $this->configurationHashes[$settings] = hash('xxh3', serialize([
            $settings->getStorageKey(),
            $settings->getStorageAdapter(),
            $this->serializeForHash($settings->getStorageAdapterOptions()),
            $parameters,
        ]));
    }

    private function serializeForHash(mixed $value): string
    {
        try {
            return serialize($value);
        } catch (\Throwable) {
            //Not everything can be serialized (e.g. closures)
            return get_debug_type($value);
        }
    }

    private function getCacheKey(SettingsMetadata $settings): string
    {
        //Use the schema hash, this is unique for the settings class and its parameters, and will change if the schema changes
        //giving us a unique cache key for the settings class, and automatically invalidates the cache if the schema changes
        //The schema hash only describes the structure of the data, so we also need to consider everything that affects the values
        $tmp = self::CACHE_KEY_PREFIX . $settings->getSchemaHash() . '_' . $this->getConfigurationHash($settings);

        if ($this->invalidateOnEnvChange) {
            $tmp .= '_' . $this->getEnvVarHash($settings);
        }
        return $tmp;
    }

    /**
     * Gets a cacheable representation of the settings object
     * @param  SettingsMetadata  $metadata
     * @param  object  $data
     * @return array
     */
    private function toCacheableRepresentation(SettingsMetadata $metadata, object $data): array
    {
        //Iterate over all settings parameters and convert them to an array
        $result = [];
        foreach ($metadata->getParameters() as $parameterMetadata) {
            $property = $parameterMetadata->getPropertyName();
            $result[$property] = PropertyAccessHelper::getProperty($data, $property);
        }

        return $result;
    }

    private function applyCacheableRepresentation(SettingsMetadata $metadata, object $data, array $cacheableData): object
    {
        //Iterate over all settings parameters and set the values from the cacheable data
        foreach ($metadata->getParameters() as $parameterMetadata) {
            $property = $parameterMetadata->getPropertyName();
            PropertyAccessHelper::setProperty($data, $property, $cacheableData[$property]);
        }

        return $data;
    }

    public function invalidateAll(): void
    {
        $this->cache->invalidateTags([self::CACHE_TAG]);
    }
}