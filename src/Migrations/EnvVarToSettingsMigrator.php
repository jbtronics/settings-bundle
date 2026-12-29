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


namespace Jbtronics\SettingsBundle\Migrations;

use Jbtronics\SettingsBundle\Exception\SettingsNotValidException;
use Jbtronics\SettingsBundle\Manager\EnvVarValueResolverInterface;
use Jbtronics\SettingsBundle\Manager\SettingsHydratorInterface;
use Jbtronics\SettingsBundle\Manager\SettingsResetterInterface;
use Jbtronics\SettingsBundle\Manager\SettingsValidatorInterface;
use Jbtronics\SettingsBundle\Metadata\MetadataManagerInterface;
use Jbtronics\SettingsBundle\Metadata\SettingsMetadata;

final class EnvVarToSettingsMigrator implements EnvVarToSettingsMigratorInterface
{
    public function __construct(
        private readonly MetadataManagerInterface $metadataManager,
        private readonly EnvVarValueResolverInterface $envVarValueResolver,
        private readonly SettingsResetterInterface $settingsResetter,
        private readonly SettingsHydratorInterface $envVarHydrator,
        private readonly SettingsValidatorInterface $settingsValidator,
    ) {
    }

    public function migrate(SettingsMetadata|string $settingsClass, bool $check_validity = true): void
    {
        if (is_string($settingsClass)) {
            $settingsMetadata = $this->metadataManager->getSettingsMetadata($settingsClass);
        } else {
            $settingsMetadata = $settingsClass;
        }

        //Load the currently stored instance of the settings
        $settings = $this->settingsResetter->newInstance($settingsMetadata);
        $settings = $this->envVarHydrator->hydrate($settings, $settingsMetadata, true);

        //If the settings should be validated, we check if the settings are valid.
        if ($check_validity) {
            $errors = $this->settingsValidator->validate($settings);
            if (count($errors) > 0) {
                throw SettingsNotValidException::createForSingleClass($settingsMetadata->getClassName(), $errors);
            }
        }


        //The settings instance already contains the values from the environment variables.
        //Now we just need to save the settings instance to the database
        $this->envVarHydrator->persist($settings, $settingsMetadata);
    }

    public function getAffectedEnvVars(SettingsMetadata|string $settingsMetadata): array
    {
        if (is_string($settingsMetadata)) {
            $settingsMetadata = $this->metadataManager->getSettingsMetadata($settingsMetadata);
        }

        $result = [];

        //Iterate over each settings parameter and check if its environment variable is set. The mode does not matter, as all
        //parameters are stored, and the environment variables (including the ones with INITIAL mode) have no effect afterwards
        foreach ($settingsMetadata->getParameters() as $parameter) {
            if (!$this->envVarValueResolver->hasValue($parameter))
            {
                continue;
            }

            $result[] = $parameter->getBaseEnvVar();
        }

        return $result;
    }
}