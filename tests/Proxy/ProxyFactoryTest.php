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

namespace Jbtronics\SettingsBundle\Tests\Proxy;

use Jbtronics\SettingsBundle\Proxy\ProxyFactory;
use Jbtronics\SettingsBundle\Proxy\ProxyFactoryInterface;
use Jbtronics\SettingsBundle\Proxy\SettingsProxyInterface;
use Jbtronics\SettingsBundle\Tests\TestApplication\Settings\SimpleSettings;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ProxyFactoryTest extends KernelTestCase
{

    /** @var ProxyFactory $proxyFactory  */
    private ProxyFactoryInterface $proxyFactory;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->proxyFactory = self::getContainer()->get(ProxyFactoryInterface::class);
        $this->assertInstanceOf(ProxyFactory::class, $this->proxyFactory);
    }

    public function testGenerateProxyClassFiles(): void
    {
        if (PHP_VERSION_ID >= 80400) {
            $this->markTestSkipped('Skipping test on PHP 8.4 and higher, because we use PHP 8.4 native objects and do not need proxy classes anymore.');
        }

        //Ensure that this method does not throw an exception
        $this->proxyFactory->generateProxyClassFiles([SimpleSettings::class]);

        //Ensure that the proxy class file was generated
        $this->assertFileExists($this->proxyFactory->getProxyFilename(SimpleSettings::class));
    }

    public function testCreateProxy(): void
    {
        $initializer = function (SimpleSettings $instance) {
            $instance->setValue1('Initialized');
        };

        /** @var SimpleSettings&SettingsProxyInterface $proxy */
        $proxy = $this->proxyFactory->createProxy(SimpleSettings::class, $initializer);
        $this->assertInstanceOf(SimpleSettings::class, $proxy);

        $this->assertTrue(LazyObjectTestHelper::isLazyObject($proxy));
        $this->assertFalse(LazyObjectTestHelper::isLazyObjectInitialized($proxy));

        //When we access a property, the proxy should be initialized
        $this->assertEquals('Initialized', $proxy->getValue1());
        $this->assertTrue(LazyObjectTestHelper::isLazyObjectInitialized($proxy));
    }

    /**
     * The proxy class must not be loaded yet, so this needs its own process
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAutoloaderGeneratesMissingProxyFile(): void
    {
        if (PHP_VERSION_ID >= 80400) {
            $this->markTestSkipped('No proxy classes are needed on PHP 8.4 and higher.');
        }

        $proxyClass = $this->proxyFactory->getProxyClassName(SimpleSettings::class);
        $proxyFile = $this->proxyFactory->getProxyFilename(SimpleSettings::class);
        if (file_exists($proxyFile)) {
            unlink($proxyFile);
        }
        $this->assertFalse(class_exists($proxyClass, false));

        //This happens for example, when a proxy object is unserialized
        $this->assertTrue(class_exists($proxyClass));
        $this->assertFileExists($proxyFile);
        $this->assertTrue(is_a($proxyClass, SimpleSettings::class, true));

        //Classes which can not be generated must not cause an error
        $this->assertFalse(class_exists($proxyClass . 'NotExisting'));
    }
}
