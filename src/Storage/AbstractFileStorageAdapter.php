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


namespace Jbtronics\SettingsBundle\Storage;

use Symfony\Contracts\Service\ResetInterface;

abstract class AbstractFileStorageAdapter implements StorageAdapterInterface, ResetInterface
{

    protected array $cache = [];

    public function __construct(
        protected readonly string $storageDirectory,
        protected readonly string $defaultFilename
    )
    {
    }

    /**
     * Clears the cached file contents, so that the files are read again on the next load. Long-running processes
     * (Messenger workers, FrankenPHP or RoadRunner worker mode) call this between two requests/messages via the
     * kernel.reset tag, otherwise they would never see changes made by other processes.
     * @return void
     */
    public function reset(): void
    {
        $this->cache = [];
    }

    public function save(string $key, array $data, array $options = []): void
    {
        //Determine which filename to use for the given key
        $filename = $options['filename'] ?? $this->defaultFilename;

        //Save the content to the file. If it is a symlink, change its target, instead of replacing the symlink with a file
        $filePath = $this->resolveSymlink($this->getFilePath($filename));

        $this->ensureDirectoryExists(dirname($filePath));

        //Lock the file for the whole read-modify-write cycle, so that concurrent saves of different keys
        //(in other processes) do not overwrite each other
        $lockHandle = fopen($filePath . '.lock', 'c');
        if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
            throw new \RuntimeException(sprintf('Could not acquire lock for settings file "%s"', $filePath));
        }

        try {
            //Always reload the current file content, as our cache might be empty (if load() was never called in this
            //process, e.g. because the settings came from the settings cache) or outdated (if another process changed the file).
            //Otherwise, we would overwrite all other keys in the file.
            $content = $this->loadCurrentFileContent($filePath) ?? [];
            $content[$key] = $data;

            //Write the content to the file
            $this->saveFileContent($filePath, $content);

            $this->cache[$filename] = $content;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    public function load(string $key, array $options = []): ?array
    {
        //Determine which filename to use for the given key
        $filename = $options['filename'] ?? $this->defaultFilename;

        //Check if we already have the content of the file in the cache, then return it (unless a reload is forced)
        if (isset($this->cache[$filename]) && !($options['always_reload_file'] ?? false)) {
            return $this->cache[$filename][$key] ?? null;
        }

        //Otherwise, try to load the content from the file
        $filePath = $this->getFilePath($filename);

        //Load the content from the file
        $this->cache[$filename] = $this->loadFileContent($filePath);

        //Return the key from the file
        return $this->cache[$filename][$key] ?? null;
    }

    /**
     * This method is called to unserialize the content of the file from the implemented file format into the normalized representation
     * Override this method to implement a different file loading mechanism
     * @param  string  $filePath
     * @return array|null
     */
    protected function loadFileContent(string $filePath): ?array
    {
        //If the file does not exist yet, return null
        if (!file_exists($filePath)) {
            return null;
        }

        //Load the content from the file
        $content = file_get_contents($filePath);

        //Unserialize the content into the normalized representation
        return $this->unserialize($content);
    }

    /**
     * Load the content of the file for modifying it. Unlike loadFileContent(), this must never return outdated content
     * (e.g. from an opcode cache), as this would overwrite the changes of other processes.
     */
    protected function loadCurrentFileContent(string $filePath): ?array
    {
        return $this->loadFileContent($filePath);
    }

    /**
     * Save the given data to the file with the given filename. Override this method to implement a different file saving mechanism
     * @param  string  $filePath
     * @param  array|null  $data
     * @return void
     */
    protected function saveFileContent(string $filePath, ?array $data): void
    {
        //Serialize the data into the implemented file format
        $content = $this->serialize($data);

        //Create the directory if it doesn't exist
        $this->ensureDirectoryExists(dirname($filePath));

        //Write the content to a temporary file first and then move it to the final location. The rename is atomic,
        //so concurrent readers never see a partially written file
        $tmpFilePath = $filePath . '.' . bin2hex(random_bytes(8)) . '.tmp';
        //Keep the permissions of the existing file. Set them before writing the content, as it might contain secrets
        $permissions = file_exists($filePath) ? fileperms($filePath) : false;
        if ($permissions !== false && touch($tmpFilePath)) {
            chmod($tmpFilePath, ($permissions & 0777) | 0200); //We need to be able to write to the file
        }

        if (file_put_contents($tmpFilePath, $content) === false) {
            throw new \RuntimeException(sprintf('Could not write settings file "%s"', $tmpFilePath));
        }

        if ($permissions !== false) {
            chmod($tmpFilePath, $permissions & 0777);
        }

        if (!rename($tmpFilePath, $filePath)) {
            @unlink($tmpFilePath);
            throw new \RuntimeException(sprintf('Could not move temporary settings file to "%s"', $filePath));
        }
    }

    /**
     * Creates the given directory (recursively), if it does not exist yet
     * @param  string  $directory
     * @return void
     */
    private function ensureDirectoryExists(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Directory "%s" was not created', $directory));
        }
    }

    /**
     * Returns the target, if the given path is a symlink, otherwise the path is returned unchanged.
     */
    private function resolveSymlink(string $filePath): string
    {
        if (!is_link($filePath)) {
            return $filePath;
        }

        $target = realpath($filePath);
        if ($target !== false) {
            return $target;
        }

        //The target does not exist yet, so realpath() can not resolve it
        $target = readlink($filePath);
        if ($target === false) {
            return $filePath;
        }

        return str_starts_with($target, '/') ? $target : dirname($filePath) . '/' . $target;
    }

    /**
     * This method is called to unserialize the content of the file from the implemented file format into the normalized representation
     * @param  string  $content
     * @return array
     */
    abstract protected function unserialize(string $content): array;

    /**
     * This method is called to serialize the normalized representation of the data into the implemented file format
     * @param  array  $data
     * @return string
     */
    abstract protected function serialize(array $data): string;

    /**
     * Retrieves a safe filename for the given filename
     * @param  string  $filename
     * @return string
     */
    protected function getSafeFilename(string $filename): string
    {
        //Remove all characters that are not a-z, 0-9, ., _, or - from filename
        return preg_replace('/[^a-z0-9._\-]/i', '_', $filename);
    }

    /**
     * Retrieves the full path to the file with the given filename option
     * @param  string  $filename
     * @return string
     */
    protected function getFilePath(string $filename): string
    {
        return $this->storageDirectory . '/' . $this->getSafeFilename($filename);
    }
}