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

declare(strict_types=1);

namespace Jbtronics\SettingsBundle\Tests\DependencyInjection;

use Jbtronics\SettingsBundle\DependencyInjection\ConfigureInjectableSettingsPass;
use Jbtronics\SettingsBundle\DependencyInjection\JbtronicsSettingsExtension;
use Jbtronics\SettingsBundle\Tests\TestApplication\Settings\SimpleSettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class ConfigureInjectableSettingsPassTest extends TestCase
{
    /**
     * @dataProvider injectableDataProvider
     * @param  bool[]  $tags The values of the injectable attribute of each tag
     */
    public function testInjectable(array $tags, bool $expected): void
    {
        $container = new ContainerBuilder();
        $definition = $container->register(SimpleSettings::class, SimpleSettings::class);
        foreach ($tags as $injectable) {
            $definition->addResourceTag(JbtronicsSettingsExtension::RESSOURCE_TAG_SETTINGS, ['injectable' => $injectable]);
        }

        (new ConfigureInjectableSettingsPass())->process($container);

        //Classes which are not injectable must stay excluded, so that they can not be autowired
        $this->assertSame(!$expected, $definition->hasTag('container.excluded'));
        $this->assertSame($expected, $definition->getFactory() !== null);
    }

    public static function injectableDataProvider(): \Generator
    {
        yield 'injectable' => [[true], true];
        yield 'not injectable' => [[false], false];
        yield 'first tag has priority (injectable)' => [[true, false], true];
        yield 'first tag has priority (not injectable)' => [[false, true], false];
    }
}
