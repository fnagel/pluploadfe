<?php

namespace FelixNagel\Pluploadfe\Utility;

/**
 * This file is part of the "pluploadfe" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

use TYPO3\CMS\Core\Crypto\HashAlgo;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * HMAC which binds an upload request to a configuration record rendered by the plugin.
 *
 * Only configuration records which are used by a rendered plugin can be used for uploads,
 * as the hash can not be generated without knowing the TYPO3 encryption key.
 */
class UploadHash
{
    /**
     * Request parameter name of the hash
     */
    public const PARAMETER_NAME = 'tx_pluploadfe_hash';

    protected const ADDITIONAL_SECRET = 'pluploadfe_upload';

    public static function generate(int $configUid): string
    {
        return self::getHashService()->hmac((string)$configUid, self::ADDITIONAL_SECRET, HashAlgo::SHA256);
    }

    public static function validate(int $configUid, string $hash): bool
    {
        if ($hash === '') {
            return false;
        }

        return self::getHashService()->validateHmac((string)$configUid, self::ADDITIONAL_SECRET, $hash, HashAlgo::SHA256);
    }

    protected static function getHashService(): HashService
    {
        return GeneralUtility::makeInstance(HashService::class);
    }
}
