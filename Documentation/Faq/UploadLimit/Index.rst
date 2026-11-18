

.. ==================================================
.. FOR YOUR INFORMATION
.. --------------------------------------------------
.. -*- coding: utf-8 -*- with BOM.

.. ==================================================
.. DEFINE SOME TEXTROLES
.. --------------------------------------------------
.. role::   underline
.. role::   typoscript(code)
.. role::   ts(typoscript)
   :class:  typoscript
.. role::   php(code)


Upload limit
^^^^^^^^^^^^

PHP
"""

Upload limit depends on following PHP limits:

- post\_max\_size

- upload\_max\_filesize

- max\_execution\_time

- max\_input\_time

- memory\_limit


**Notice**

If you need to upload very big files, please try using the :ref:`chunked upload feature <chunked-upload-feature>`.


Configuration
"""""""""""""

The maximum file size of the configuration record (`max_file_size`, e.g. "512M") limits the total size of each
file, including chunked uploads.


Uploads are rate limited: 100 started file uploads per hour and IP address (chunks are not counted).
The limit can be changed in `config/system/additional.php`:

.. code-block:: php

   $GLOBALS['TYPO3_CONF_VARS']['SYS']['rateLimiter']['pluploadfe-upload'] = [
       'limit' => 200,
       'interval' => '1 hour',
   ];

   // Disable rate limiting
   $GLOBALS['TYPO3_CONF_VARS']['SYS']['rateLimiter']['pluploadfe-upload'] = [
       'policy' => 'no_limit',
   ];
