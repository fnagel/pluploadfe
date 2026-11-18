<?php

namespace FelixNagel\Pluploadfe\Middleware;

/**
 * This file is part of the "pluploadfe" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

use FelixNagel\Pluploadfe\Exception\AuthenticationException;
use FelixNagel\Pluploadfe\Exception\InvalidArgument;
use FelixNagel\Pluploadfe\Exception\InvalidArgumentException;
use FelixNagel\Pluploadfe\Exception\RateLimitExceededException;
use FelixNagel\Pluploadfe\Utility\Filesystem;
use FelixNagel\Pluploadfe\Utility\FileValidation;
use FelixNagel\Pluploadfe\Utility\UploadHash;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\RateLimiter\RateLimiterFactory;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

/**
 * This class uploads files.
 */
class Upload implements MiddlewareInterface
{
    /**
     * @var string
     */
    public const SESSION_KEY_PREFIX = 'tx_pluploadfe_';

    /**
     * Rate limiter ID, can be overridden via $GLOBALS['TYPO3_CONF_VARS']['SYS']['rateLimiter']['pluploadfe-upload']
     */
    public const RATE_LIMITER_ID = 'pluploadfe-upload';

    protected ?ServerRequestInterface $request = null;

    protected bool $chunkedUpload = false;

    /**
     * Index of the current chunk (zero based)
     */
    protected int $chunk = 0;

    /**
     * Total number of chunks (0 or 1 if not chunked)
     */
    protected int $chunks = 0;

    protected ?FrontendUserAuthentication $feUserObj = null;

    /**
     * The UID of the config record
     */
    protected ?int $uid = null;

    protected ?array $configuration = null;

    protected string $uploadPath = '';

    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uid = $request->getParsedBody()['tx_pluploadfe'] ?? $request->getQueryParams()['tx_pluploadfe'] ?? null;

        if ($uid === null) {
            return $handler->handle($request);
        }

        try {
            if ($request->getMethod() !== 'POST') {
                throw new InvalidArgumentException('No file submitted.');
            }

            $this->uid = (int)$uid;
            $this->request = $request;

            // Make sure the configuration record is used by a rendered plugin
            $hash = $request->getQueryParams()[UploadHash::PARAMETER_NAME]
                ?? $request->getParsedBody()[UploadHash::PARAMETER_NAME] ?? '';
            if (!is_string($hash) || !UploadHash::validate($this->uid, $hash)) {
                throw new InvalidArgument\InvalidConfigurationException('Configuration record not found or invalid.');
            }

            $this->configuration = $this->getUploadConfig($this->uid);
            $this->feUserObj = $request->getAttribute('frontend.user');

            $this->handleUpload();

            // Return JSON-RPC response if upload process is successfully finished
            return $this->getResponse([
                'result' => null,
                'id' => 'id',
            ]);
        } catch (AuthenticationException $exception) {
            return $this->getResponse($this->getErrorResponseContent($exception), 403);
        } catch (RateLimitExceededException $exception) {
            return $this->getResponse($this->getErrorResponseContent($exception), 429);
        } catch (InvalidArgumentException $exception) {
            return $this->getResponse($this->getErrorResponseContent($exception), 410);
        } catch (\Throwable $exception) {
            // Unexpected error: log details, but do not expose them
            GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)->error(
                'Upload failed: '.$exception->getMessage(),
                ['exception' => $exception, 'config' => $this->uid]
            );

            return $this->getResponse(
                $this->getErrorResponseContent(new InvalidArgumentException('Upload failed.')),
                404
            );
        }
    }

    /**
     * Get JSON payload for error responses and add message to session.
     */
    protected function getErrorResponseContent(\Exception $exception): array
    {
        $className = str_replace('Exception', '', $exception::class);
        $classNameShort = substr($className, strrpos($className, '\\') + 1);
        $key = GeneralUtility::camelCaseToLowerCaseUnderscored($classNameShort);

        $data = [
            'message' => $exception->getMessage(),
            'messageKey' => $key,
            'messageArguments' => [
                'filename' => empty($_FILES) ? null : $this->getFileName(),
            ],
        ];

        if (!empty($this->configuration['save_session'])) {
            $this->updateDataInSession($data, 'messages');
        }

        return [
            'error' => array_merge($data, [
                'code' => $exception->getCode(),
            ]),
            'id' => '',
        ];
    }

    /**
     * Get JSON response for plupload
     */
    protected function getResponse(array $payload, int $status = 200): ResponseInterface
    {
        $response = new JsonResponse([], $status, [
            'Expires' => 'Mon, 26 Jul 1997 05:00:00 GMT',
            'Last-Modified' => gmdate('D, d M Y H:i:s').' GMT',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, post-check=0, pre-check=0',
        ]);

        $response->setPayload(array_merge([
            'jsonrpc' => '2.0',
            'config' => (string)$this->uid,
        ], $payload));

        return $response;
    }

    /**
     * Handles incoming upload requests.
     */
    public function handleUpload()
    {
        if (!count($this->configuration)) {
            throw new InvalidArgument\InvalidConfigurationException('Configuration record not found or invalid.');
        }

        $this->processConfig();
        $this->checkUploadConfig();

        // Check for valid FE user
        if ($this->configuration['feuser_required'] && empty($this->getFeUser()->user['username'])) {
            throw new AuthenticationException('TYPO3 user session invalid.');
        }

        // One file or chunked?
        $this->chunk = max(0, (int)($_REQUEST['chunk'] ?? 0));
        $this->chunks = max(0, (int)($_REQUEST['chunks'] ?? 0));
        $this->chunkedUpload = $this->chunks > 1;

        if ($this->chunk > 0 && $this->chunk >= $this->chunks) {
            throw new InvalidArgument\InvalidChunkException('Invalid chunk.');
        }

        // Check file extension
        FileValidation::checkFileExtension($this->getFileName(), $this->configuration['extensions']);

        if ($this->chunk > 0) {
            // Continue a chunked upload
            $this->uploadPath = $this->getChunkedUploadPath();
        } else {
            // A new file upload starts
            $this->checkRateLimit();

            $this->uploadPath = $this->getUploadDir(
                $this->configuration['upload_path'],
                $this->getUserDirectory(),
                $this->configuration['obscure_dir']
            );
        }

        $this->uploadFile();
    }

    /**
     * Limit the number of started file uploads per IP address.
     */
    protected function checkRateLimit(): void
    {
        $limiter = GeneralUtility::makeInstance(RateLimiterFactory::class)->createRequestBasedLimiter(
            $this->request,
            [
                'id' => self::RATE_LIMITER_ID,
                'policy' => 'sliding_window',
                'limit' => 100,
                'interval' => '1 hour',
            ]
        );

        if (!$limiter->consume()->isAccepted()) {
            throw new RateLimitExceededException('Too many uploads, please try again later.');
        }
    }

    /**
     * Get upload path of the chunked upload in progress and make sure the chunk is the expected one.
     */
    protected function getChunkedUploadPath(): string
    {
        $state = $this->getSessionData('chunk');

        if (!is_array($state)
            || ($state['name'] ?? null) !== $this->getFileName()
            || ($state['chunks'] ?? null) !== $this->chunks
            || ($state['next'] ?? null) !== $this->chunk
            || !file_exists($state['path'].DIRECTORY_SEPARATOR.$this->getFileName().'.part')
        ) {
            $this->saveDataInSession(null, 'chunk');
            throw new InvalidArgument\InvalidChunkException('Invalid chunk.');
        }

        return $state['path'];
    }

    /**
     * Maximum file size in bytes (0: no limit)
     */
    protected function getMaxFileSize(): int
    {
        return FileValidation::getFileSizeInBytes((string)$this->configuration['max_file_size']);
    }

    protected function getFeUser(): FrontendUserAuthentication
    {
        return $this->feUserObj;
    }

    /**
     * Get subdirectory based upon user data.
     */
    protected function getUserDirectory(): string
    {
        $record = $this->getFeUser()->user;
        $field = $this->configuration['feuser_field'];

        switch ($field) {
            case 'name':
            case 'username':
                $directory = $record[$field];
                break;

            case 'fullname':
                $parts = [$record['first_name'], $record['middle_name'], $record['last_name']];
                $directory = implode('_', array_values(array_filter($parts)));
                break;

            case 'uid':
            case 'pid':
                $directory = (string) $record[$field];
                break;

            case 'lastlogin':
                try {
                    $date = new \DateTime('@'.$record[$field]);
                    $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
                    $directory = strftime('%Y%m%d-%H', $date->format('U'));
                } catch (\Exception $exception) {
                    $directory = 'checkTimezone';
                }

                break;

            default:
                $directory = '';
        }

        return preg_replace('#[^0-9a-zA-Z\-\.]#', '_', $directory);
    }

    protected function checkUploadConfig(): void
    {
        if ((string) $this->configuration['extensions'] === '') {
            throw new InvalidArgument\InvalidConfigurationException('Missing allowed file extension configuration.');
        }

        if (!FileValidation::isValidFileSizeMeasurement((string)$this->configuration['max_file_size'])) {
            throw new InvalidArgument\InvalidConfigurationException('Invalid maximum file size configuration.');
        }

        if (!Filesystem::isPathValid($this->configuration['upload_path'])) {
            throw new InvalidArgument\InvalidUploadDirectoryException('Upload directory not valid.');
        }
    }

    /**
     * Gets the plugin configuration.
     */
    protected function getUploadConfig(int $configUid): array
    {
        $context = GeneralUtility::makeInstance(Context::class);
        $select = 'uid, upload_path, extensions, feuser_required, feuser_field, save_session, obscure_dir, check_mime, max_file_size';
        $table = 'tx_pluploadfe_config';
        $where = $table.'.hidden = 0';
        $where .= ' AND '.$table.'.starttime <= '.$context->getPropertyFromAspect('date', 'timestamp');
        $where .= ' AND ('.$table.'.endtime = 0 OR '.$table.'.endtime > '.$context->getPropertyFromAspect('date', 'timestamp').')';

        return BackendUtility::getRecord($table, $configUid, $select, $where, true) ?? [];
    }

    /**
     * Process the configuration.
     */
    protected function processConfig(): void
    {
        // Make sure FAL references work
        $resourceFactory = GeneralUtility::makeInstance(ResourceFactory::class);
        $this->configuration['upload_path'] = $resourceFactory
            ->retrieveFileOrFolderObject($this->configuration['upload_path'])
            ->getPublicUrl();

        // Make sure no user based path is added when there is no user available
        if (!$this->configuration['feuser_required']) {
            $this->configuration['feuser_field'] = '';
        }
    }

    /**
     * Gets the uploaded file name from request.
     */
    protected function getFileName(): string
    {
        $filename = uniqid('file_', true);

        if (isset($_REQUEST['name'])) {
            $filename = $_REQUEST['name'];
        } elseif (!empty($_FILES)) {
            $filename = $_FILES['file']['name'];
        }

        return preg_replace('#[^\w\._]+#', '_', $filename);
    }

    /**
     * Checks and creates the upload directory.
     */
    protected function getUploadDir(string $path, string $subDirectory = '', bool $obscure = false): string
    {
        // Make sure we have no trailing slash
        $path = GeneralUtility::dirname($path);

        // Subdirectory
        if ($subDirectory !== '') {
            $path = $path.DIRECTORY_SEPARATOR.$subDirectory;
        }

        // Obscure directory
        if ($obscure) {
            $path = $path.DIRECTORY_SEPARATOR.Filesystem::getRandomDirName(20);
        }

        Filesystem::createFolder($path);

        return $path;
    }

    /**
     * Handles file upload.
     *
     * Copyright 2013, Moxiecode Systems AB
     * Released under GPL License.
     *
     * License: http://www.plupload.com/license
     * Contributing: http://www.plupload.com/contributing
     */
    protected function uploadFile(): void
    {
        // Temp file of the current upload
        $partFilePath = $this->uploadPath.DIRECTORY_SEPARATOR.$this->getFileName().'.part';

        // Size of the already uploaded chunks
        $size = 0;
        if ($this->chunk > 0) {
            $size = (int)filesize($partFilePath);
        }

        // Open temp file: only append when continuing a chunked upload
        if (!$out = @fopen($partFilePath, $this->chunk > 0 ? 'ab' : 'wb')) {
            throw new InvalidArgumentException('Failed to open output stream.', 102);
        }

        if (!empty($_FILES)) {
            if ($_FILES['file']['error'] || !is_uploaded_file($_FILES['file']['tmp_name'])) {
                throw new InvalidArgumentException('Failed to move uploaded file.', 103);
            }

            // Read binary input stream and append it to temp file
            if (!$in = @fopen($_FILES['file']['tmp_name'], 'rb')) {
                throw new InvalidArgumentException('Failed to open input stream.', 101);
            }
        } elseif (!$in = @fopen('php://input', 'rb')) {
            throw new InvalidArgumentException('Failed to open input stream.', 101);
        }

        $maxSize = $this->getMaxFileSize();
        while ($buff = fread($in, 4096)) {
            $size += strlen($buff);

            if ($maxSize > 0 && $size > $maxSize) {
                @fclose($out);
                @fclose($in);
                $this->removeFailedUpload($partFilePath);

                throw new InvalidArgument\InvalidFileSizeException('File size exceeds the allowed maximum.');
            }

            fwrite($out, $buff);
        }

        @fclose($out);
        @fclose($in);

        // Check if file has been uploaded
        if (!$this->chunkedUpload || $this->chunk === $this->chunks - 1) {
            if ($this->chunkedUpload) {
                $this->saveDataInSession(null, 'chunk');
            }

            $this->processFile($partFilePath);

            return;
        }

        // Save state of the chunked upload
        $this->saveDataInSession([
            'path' => $this->uploadPath,
            'name' => $this->getFileName(),
            'chunks' => $this->chunks,
            'next' => $this->chunk + 1,
        ], 'chunk');
    }

    /**
     * Remove file (and obscured directory if empty) of a failed upload.
     */
    protected function removeFailedUpload(string $filePath): void
    {
        @unlink($filePath);

        if ($this->chunkedUpload) {
            $this->saveDataInSession(null, 'chunk');
        }

        if ($this->configuration['obscure_dir']) {
            @rmdir($this->uploadPath);
        }
    }

    /**
     * Process uploaded file: move the temp file to its final (unique) path and validate it.
     */
    protected function processFile(string $partFilePath): void
    {
        // Strip the temp suffix off, never overwrite existing files
        $filePath = Filesystem::getUniqueFilePath($this->uploadPath.DIRECTORY_SEPARATOR.$this->getFileName());
        if (!rename($partFilePath, $filePath)) {
            $this->removeFailedUpload($partFilePath);
            throw new InvalidArgumentException('Failed to store uploaded file.', 104);
        }

        // We already checked if the file extension is allowed, so we need to check if the mime type is adequate.
        // If mime type is not allowed: remove file.
        if ($this->configuration['check_mime'] && !FileValidation::checkMimeType($filePath)) {
            $this->removeFailedUpload($filePath);
            throw new InvalidArgument\InvalidMimeTypeException('File mime type is not allowed.');
        }

        GeneralUtility::fixPermissions($filePath);

        if ($this->configuration['save_session']) {
            $this->updateDataInSession($filePath);
        }
    }

    /**
     * Store file in session.
     */
    protected function updateDataInSession(mixed $filePath, string $key = 'files')
    {
        $currentData = $this->getSessionData($key);

        if (!is_array($currentData)) {
            $currentData = [];
        }

        $currentData[] = $filePath;

        $this->saveDataInSession($currentData, $key);
    }

    /**
     * Store session data.
     */
    protected function saveDataInSession(mixed $data, string $key = 'data')
    {
        $this->getFeUser()->setAndSaveSessionData(self::SESSION_KEY_PREFIX.$this->uid.'_'.$key, $data);
    }

    /**
     * Get session data.
     *
     * @return mixed
     */
    protected function getSessionData(string $key = 'data')
    {
        return $this->getFeUser()->getSessionData(self::SESSION_KEY_PREFIX.$this->uid.'_'.$key);
    }
}
