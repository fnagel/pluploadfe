<?php

namespace FelixNagel\Pluploadfe\Controller;

/**
 * This file is part of the "pluploadfe" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

use FelixNagel\Pluploadfe\Exception\Exception;
use FelixNagel\Pluploadfe\Utility\FileValidation;
use FelixNagel\Pluploadfe\Utility\Frontend;
use FelixNagel\Pluploadfe\Utility\UploadHash;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Attribute\AsAllowedCallable;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\SystemResource\Publishing\SystemResourcePublisherInterface;
use TYPO3\CMS\Core\SystemResource\Publishing\UriGenerationOptions;
use TYPO3\CMS\Core\SystemResource\SystemResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Plugin 'pluploadfe_pi1' for the 'pluploadfe' extension.
 */
class Pi1Controller extends AbstractPlugin
{
    protected string $prefixId = 'tx_pluploadfe_pi1';

    protected string $scriptRelPath = 'Classes/Controller/Pi1Controller.php';

    protected string $localizationFile = 'EXT:pluploadfe/Resources/Private/Language/locallang.xlf';

    protected string $extKey = 'pluploadfe';

    protected int $configUid;

    protected string $uid;

    protected string $templateHtml;

    protected ?array $configuration = [];

    /**
     * The main method of the PlugIn.
     */
    #[AsAllowedCallable]
    public function main(string $content, array $conf): string
    {
        $this->conf = $conf;

        // Set config record uid
        if (isset($this->conf['configUid']) && $this->conf['configUid'] !== '') {
            $this->configUid = (int) $this->conf['configUid'];
        } else {
            // @extensionScannerIgnoreLine
            $this->configUid = (int) $this->cObj->data['tx_pluploadfe_config'];
        }

        // Set identifier
        if (isset($this->conf['uid']) && $this->conf['uid'] !== '') {
            $this->uid = (string) $this->conf['uid'];
        } else {
            $this->uid = (string) $this->configUid;
        }

        $this->getUploadConfig();
        // @extensionScannerIgnoreLine
        $this->getTemplateFile();
        $this->checkConfig();

        $this->renderCode();

        return $this->pi_wrapInBaseClass($this->getHtml());
    }

    /**
     * Checks config.
     */
    protected function getUploadConfig()
    {
        $select = 'extensions, max_file_size';
        $table = 'tx_pluploadfe_config';
        $where = $this->getFeEnableFields($table);

        $this->configuration = BackendUtility::getRecord($table, $this->configUid, $select, $where, false);
    }

    /**
     * Checks config.
     */
    protected function checkConfig(): bool
    {
        if ($this->uid !== '' &&
            $this->templateHtml !== '' &&
            $this->configUid > 0 &&
            is_array($this->configuration) &&
            $this->configuration['extensions'] !== '' &&
            FileValidation::isValidFileSizeMeasurement((string)$this->configuration['max_file_size'])
        ) {
            return true;
        }

        throw new Exception('Invalid configuration');
    }

    /**
     * Function to parse the template.
     */
    protected function renderCode(): void
    {
        // Extract subparts from the template
        // @extensionScannerIgnoreLine
        $templateMain = $this->templateService->getSubpart($this->templateHtml, '###TEMPLATE_CODE###');

        // Fill marker array
        $markerArray = $this->getDefaultMarker();
        $markerArray['###UPLOAD_FILE###'] = Frontend::getSiteUrl().'index.php?'.http_build_query([
            'tx_pluploadfe' => $this->configUid,
            UploadHash::PARAMETER_NAME => UploadHash::generate($this->configUid),
        ]);

        // Replace markers in the template
        // @extensionScannerIgnoreLine
        $content = $this->templateService->substituteMarkerArray($templateMain, $markerArray);

        // Add JS code
        // @extensionScannerIgnoreLine
        $this->getPageRenderer()->addJsFooterInlineCode(
            $this->prefixId.'_'.$this->uid,
            $content,
            csp: true
        );

        // Add JS localization
        // @extensionScannerIgnoreLine
        $this->getPageRenderer()->addInlineLanguageLabelFile(
            'EXT:pluploadfe/Resources/Private/Language/locallang.js.xlf'
        );
    }

    /**
     * Function to parse the template.
     */
    protected function getHtml(): string
    {
        // Extract subparts from the template
        // @extensionScannerIgnoreLine
        $templateMain = $this->templateService->getSubpart($this->templateHtml, '###TEMPLATE_CONTENT###');

        // Fill marker array
        $markerArray = $this->getDefaultMarker();
        $markerArray['###INFO_1###'] = $this->pi_getLL('info_1');
        $markerArray['###INFO_2###'] = $this->pi_getLL('info_2');

        // Replace markers in the template
        // @extensionScannerIgnoreLine
        return $this->templateService->substituteMarkerArray($templateMain, $markerArray);
    }

    /**
     * Function to render the default marker.
     */
    protected function getDefaultMarker(): array
    {
        // Allow alphanumeric characters only, as the extensions are rendered in an inline script (prevent XSS)
        $extensionsArray = array_filter(preg_replace(
            '/[^a-zA-Z0-9]/',
            '',
            GeneralUtility::trimExplode(',', $this->configuration['extensions'], true)
        ));
        $maxFileSizeInBytes = (GeneralUtility::getMaxUploadFileSize() * 1024) - 1024;

        $markerArray = [];
        $markerArray['###UID###'] = $this->uid;
        // @extensionScannerIgnoreLine
        $markerArray['###LANGUAGE###'] = $this->getLanguage()->getTypo3Language();
        $markerArray['###RESOURCES_PATH###'] = $this->getPublicResourcesUri();
        $markerArray['###FILE_EXTENSIONS###'] = implode(',', $extensionsArray);
        $markerArray['###FILE_MAX_SIZE###'] = $maxFileSizeInBytes;
        // Total file size limit (including chunked uploads) of the configuration record (0: no limit)
        $markerArray['###FILE_MAX_SIZE_TOTAL###'] = FileValidation::getFileSizeInBytes(
            (string)$this->configuration['max_file_size']
        );

        return $markerArray;
    }

    /**
     * Get the public URI of the "Resources/Public" folder (without trailing slash).
     */
    protected function getPublicResourcesUri(): string
    {
        $resource = GeneralUtility::makeInstance(SystemResourceFactory::class)
            ->createPublicResource('EXT:'.$this->extKey.'/Resources/Public/');
        $uri = GeneralUtility::makeInstance(SystemResourcePublisherInterface::class)->generateUri(
            $resource,
            $this->getRequest(),
            new UriGenerationOptions(absoluteUri: true, cacheBusting: false)
        );

        return rtrim((string)$uri, '/');
    }

    /**
     * Function to fetch the template file.
     */
    protected function getTemplateFile(): void
    {
        $templateFile = (array_key_exists('templateFile', $this->conf) && trim($this->conf['templateFile']) !== '') ?
            trim($this->conf['templateFile']) : 'EXT:pluploadfe/Resources/Private/Templates/template.html';

        // Get the template
        $this->templateHtml = file_get_contents($this->sanitizeTemplateFile($templateFile));

        if (!$this->templateHtml) {
            throw new Exception('Error while fetching the template file: '.$templateFile);
        }
    }

    protected function sanitizeTemplateFile(string $file): string
    {
        $sanitizedFile = GeneralUtility::getFileAbsFileName($file);

        if (empty($sanitizedFile)) {
            throw new Exception('Invalid template file: '.$file);
        }

        return $sanitizedFile;
    }

    protected function getPageRenderer(): PageRenderer
    {
        return GeneralUtility::makeInstance(PageRenderer::class);
    }

    protected function getFeEnableFields(string $table): string
    {
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class);
        $expressionBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable($table)
            ->expr();

        return $expressionBuilder->and(...$pageRepository->getDefaultConstraints($table));
    }
}
