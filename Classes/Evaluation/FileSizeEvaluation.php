<?php

namespace FelixNagel\Pluploadfe\Evaluation;

/**
 * This file is part of the "pluploadfe" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

use FelixNagel\Pluploadfe\Utility\FileValidation;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * TCA evaluation for file size measurements like "512M", "1G" or "800K".
 *
 * Invalid values are not saved.
 */
class FileSizeEvaluation
{
    public function evaluateFieldValue(string $value, string $is_in, bool &$set): string
    {
        $value = strtoupper(trim($value));

        if (!FileValidation::isValidFileSizeMeasurement($value)) {
            $set = false;
            $this->addErrorMessage($value);
        }

        return $value;
    }

    protected function addErrorMessage(string $value): void
    {
        $languageService = GeneralUtility::makeInstance(LanguageServiceFactory::class)
            ->createFromUserPreferences($GLOBALS['BE_USER'] ?? null);

        $message = GeneralUtility::makeInstance(
            FlashMessage::class,
            sprintf(
                $languageService->sL(
                    'LLL:EXT:pluploadfe/Resources/Private/Language/locallang_db.xlf:tx_pluploadfe_config.max_file_size.invalid'
                ),
                $value
            ),
            '',
            ContextualFeedbackSeverity::ERROR,
            true
        );

        GeneralUtility::makeInstance(FlashMessageService::class)
            ->getMessageQueueByIdentifier()
            ->enqueue($message);
    }
}
