<?php

namespace FelixNagel\Pluploadfe\Utility;

/**
 * This file is part of the "pluploadfe" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

use FelixNagel\Pluploadfe\Exception\InvalidArgument\InvalidUploadDirectoryException;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Filesystem.
 */
class Filesystem
{
    /**
     * Check if path is allowed and valid.
     *
     * @param $path
     * @return bool
     */
    public static function isPathValid($path)
    {
        return ((string) $path !== '' && GeneralUtility::isAllowedAbsPath(self::getPublicPath().$path));
    }

    /**
     * Create upload folder.
     *
     * @param string $uploadPath
     */
    public static function createFolder($uploadPath)
    {
        if (file_exists($uploadPath)) {
            return;
        }

        // Create target dir
        try {
            GeneralUtility::mkdir_deep(self::getPublicPath() . $uploadPath);
        } catch (\Exception $exception) {
            throw new InvalidUploadDirectoryException('Failed to create upload directory.', $exception->getCode(), $exception);
        }
    }

    /**
     * Get a file path which does not exist yet.
     *
     * If the file already exists, a number is appended to the file name (e.g. "file_01.jpg"), like the TYPO3 core does.
     */
    public static function getUniqueFilePath(string $filePath): string
    {
        $pathInfo = pathinfo($filePath);
        $extension = isset($pathInfo['extension']) ? '.'.$pathInfo['extension'] : '';

        $uniqueFilePath = $filePath;
        for ($i = 1; file_exists($uniqueFilePath); ++$i) {
            $suffix = $i <= 99 ? sprintf('%02d', $i) : bin2hex(random_bytes(4));
            $uniqueFilePath = $pathInfo['dirname'].DIRECTORY_SEPARATOR.$pathInfo['filename'].'_'.$suffix.$extension;
        }

        return $uniqueFilePath;
    }

    public static function getPublicPath(): string
    {
        return Environment::getPublicPath().'/';
    }

    /**
     * Generate random string.
     *
     * @param int $length
     * @return string
     */
    public static function getRandomDirName($length = 10)
    {
        $set = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIKLMNPQRSTUVWXYZ0123456789';
        $string = '';

        for ($i = 1; $i <= $length; ++$i) {
            $string .= $set[random_int(0, (strlen($set) - 1))];
        }

        return $string;
    }
}
