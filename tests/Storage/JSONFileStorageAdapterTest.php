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

namespace Jbtronics\SettingsBundle\Tests\Storage;

use Jbtronics\SettingsBundle\Storage\JSONFileStorageAdapter;
use PHPUnit\Framework\TestCase;

class JSONFileStorageAdapterTest extends TestCase
{
    use FileAdapterTestTrait;

    private const STORAGE_DIR = __DIR__.'/../TestApplication/var/settings_test';

    private JSONFileStorageAdapter $service;

    protected function setUp(): void
    {
        //Remove the storage directory for a clean test
        $this->cleanStorageDir(self::STORAGE_DIR);
        $this->service = new JSONFileStorageAdapter(self::STORAGE_DIR, 'settings.json');
    }

    public function testSaveAndLoad(): void
    {
        $this->service->save('test', ['test' => 'value']);

        //Afterward a file should exist
        $this->assertFileExists(self::STORAGE_DIR.'/settings.json');
        $this->assertEquals(['test' => ['test' => 'value']], json_decode(file_get_contents(self::STORAGE_DIR.'/settings.json'), true));

        //We should be able to save files with different filenames
        $this->service->save('other_file', ['test' => 'value'], ['filename' => 'test.json']);
        $this->assertFileExists(self::STORAGE_DIR.'/test.json');

        //When we save more data, then it should be added to the existing file
        $this->service->save('test2', ['test' => 'value', 'test2' => 'value2']);
        $this->assertEquals([
            'test' => ['test' => 'value'],
            'test2' => ['test' => 'value', 'test2' => 'value2']
        ], json_decode(file_get_contents(self::STORAGE_DIR.'/settings.json'), true, 512, JSON_THROW_ON_ERROR));

        //We should be able to load the data again
        $this->assertEquals(['test' => 'value'], $this->service->load('test'));
        $this->assertEquals(['test' => 'value', 'test2' => 'value2'], $this->service->load('test2'));

        //We should be able to load the data again with a different filename
        $this->assertEquals(['test' => 'value'], $this->service->load('other_file', ['filename' => 'test.json']));

        //This should also work fine with the always_reload_file option set
        $this->assertEquals(['test' => 'value'], $this->service->load('other_file', ['filename' => 'test.json' ,'always_reload_file' => true]));

        //If we request a key that does not exist, then it should return null
        $this->assertNull($this->service->load('does_not_exist'));

        //Or if we request a file that does not exist
        $this->assertNull($this->service->load('does_not_exist', ['filename' => 'does_not_exist.json']));
    }

    public function testSaveWithoutPriorLoadKeepsOtherKeys(): void
    {
        $this->service->save('test', ['test' => 'value']);

        //A fresh instance (e.g. in a new request, where the settings were retrieved from the settings cache) never
        //called load() before saving. This must not remove the other keys from the file
        $other = new JSONFileStorageAdapter(self::STORAGE_DIR, 'settings.json');
        $other->save('test2', ['test2' => 'value2']);

        $this->assertEquals(['test' => 'value'], $other->load('test'));
        $this->assertEquals(['test2' => 'value2'], $other->load('test2'));

        //The first instance must not overwrite the changes of the other instance with its outdated cache either
        $this->service->save('test3', ['test3' => 'value3']);
        $this->assertEquals(['test2' => 'value2'], $this->service->load('test2'));
        $this->assertEquals(['test3' => 'value3'], $this->service->load('test3'));
    }

    public function testLoadUsesCacheUnlessReloadIsForced(): void
    {
        $this->service->save('test', ['test' => 'value']);
        $this->assertEquals(['test' => 'value'], $this->service->load('test'));

        //Simulate a change of the file by another process
        file_put_contents(self::STORAGE_DIR.'/settings.json', json_encode(['test' => ['test' => 'changed']]));
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate(self::STORAGE_DIR.'/settings.json', true);
        }

        //By default the cached content is used
        $this->assertEquals(['test' => 'value'], $this->service->load('test'));

        //With the always_reload_file option the file is read again
        $this->assertEquals(['test' => 'changed'], $this->service->load('test', ['always_reload_file' => true]));

        //After a reset the file is read again
        file_put_contents(self::STORAGE_DIR.'/settings.json', json_encode(['test' => ['test' => 'reset']]));
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate(self::STORAGE_DIR.'/settings.json', true);
        }
        $this->service->reset();
        $this->assertEquals(['test' => 'reset'], $this->service->load('test'));
    }

    /**
     * @dataProvider symlinkDataProvider
     */
    public function testSaveKeepsSymlinkAndPermissions(bool $targetExists): void
    {
        $sharedDir = self::STORAGE_DIR . '_shared';
        $target = $sharedDir . '/shared.json';
        $link = self::STORAGE_DIR . '/settings.json';
        $this->cleanStorageDir($sharedDir);
        mkdir($sharedDir, 0777, true);
        mkdir(self::STORAGE_DIR, 0777, true);

        try {
            symlink('../settings_test_shared/shared.json', $link);
            if ($targetExists) {
                file_put_contents($target, '{"old":{"a":1}}');
                chmod($target, 0600);
            }

            $this->service->save('new', ['b' => 2]);

            clearstatcache();
            $this->assertTrue(is_link($link));
            $this->assertEquals($targetExists ? ['old' => ['a' => 1], 'new' => ['b' => 2]] : ['new' => ['b' => 2]],
                json_decode(file_get_contents($target), true));
            if ($targetExists) {
                $this->assertSame(0600, fileperms($target) & 0777);
            }
        } finally {
            unlink($link);
            $this->cleanStorageDir($sharedDir);
        }
    }

    public static function symlinkDataProvider(): \Generator
    {
        yield 'existing target' => [true];
        yield 'missing target' => [false];
    }
}
