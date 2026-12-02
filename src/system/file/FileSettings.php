<?php
/**
* Ozz micro framework
* Author: Shakir
* Contact: shakeerwahid@gmail.com
*/

namespace Ozz\Core\system\file;

use Ozz\Core\Err;
use Ozz\Core\Lang;

trait FileSettings {

  private static $cloudProvider = null; // null | 's3' | 'r2'
  private static $cloudConfig = [];
  private static $cloudTempDir = null;
  private static $cloudTempFiles = [];

  /**
   * Upload each image
   * @param string $img Image
   * @param string $tmp Temp name
   * @param string $dir Directory
   * @param int $qlt Quality
   * @param array $copies Copies settings
   */
  private static function uploadEachImage($img, $tmp=null, $dir=null, $qlt=null, $copies=false){
    $ext = strtolower(pathinfo($img, PATHINFO_EXTENSION));
    $targetFormat = self::$settings['convert_to'] ?? $ext;

    if($ext !== 'svg'){
      $im = self::createImageResource($tmp);

      if($im && ($ext === 'png' || $ext === 'webp')){
        imagealphablending($im, false);
        imagesavealpha($im, true);
      }

      if(!$copies){
        $image = self::saveImageResource( $im, $dir, $targetFormat, $qlt );
      }
    } else {
      $svgContent = file_get_contents($tmp);

      // SVG Sanitization - Set allowed element
      $sanitizedSVG = false;
      $conf = defined('CMS_CONFIG') ? CMS_CONFIG : CONFIG;
      if($conf['SANITIZE_SVG'] === true) {
        $wildcard = $conf['SANITIZE_SVG_ALLOWED_ELEMENTS'] ? $conf['SANITIZE_SVG_ALLOWED_ELEMENTS'] : [];
        $sanitizedSVG = esc_svg($svgContent, $wildcard);
      }

      $dom = new \DOMDocument();
      if($sanitizedSVG){
        $dom->loadXML($sanitizedSVG);
      } else {
        $dom->loadXML($svgContent);
      }
      $im = file_put_contents($dir, $dom->saveXML()) !== false ? $img : false;
      !$copies ? $image = $img : false;
    }

    if (isset($copies) && $copies === true) {
      return isset($im) ? $im : false;
    } else {
      return isset($image) ? true : false;
    }
  }

  /**
   * Create GD image resource
   */
  private static function createImageResource($tmp) {
    $info = getimagesize($tmp);

    if(!$info){
      return false;
    }

    return match($info[2]){
      IMAGETYPE_JPEG => imagecreatefromjpeg($tmp),
      IMAGETYPE_PNG  => imagecreatefrompng($tmp),
      IMAGETYPE_GIF  => imagecreatefromgif($tmp),
      IMAGETYPE_WEBP => imagecreatefromwebp($tmp),
      IMAGETYPE_BMP  => imagecreatefrombmp($tmp),
      default        => false,
    };
  }

  /**
   * Save GD image resource
   */
  private static function saveImageResource( $image, $path, $format, $quality = 100 ){
    return match ($format) {
      'gif'         => @imagegif($image, $path),
      'jpg',
      'jpeg'        => @imagejpeg($image, $path, $quality),
      'png'         => @imagepng($image, $path),
      'bmp'         => @imagebmp($image, $path, $quality),
      'webp'        => self::saveAsWebp($image, $path, $quality),
      default       => false,
    };
  }

  private static function saveAsWebp($image, $path, $quality) {
    if (!$image instanceof \GdImage) {
      return false;
    }

    if (!imageistruecolor($image)) {
      imagepalettetotruecolor($image);
    }

    return @imagewebp($image, $path, $quality);
  }

  /**
   * Set Up File Name
   * @param $setts Settings to get rename options
   * @param $name Current name
   */
  private static function setName($setts, $name, $format = null){
    $ext = $format ?: pathinfo($name, PATHINFO_EXTENSION);
    $baseName = pathinfo($name, PATHINFO_FILENAME);
    if(isset($setts['rename']) && $setts['rename'] !== ''){
      $baseName = ( $setts['rename'] === 'rand' || $setts['rename'] === 'random' )
        ? bin2hex(random_bytes(8))
        : $setts['rename'];
    }

    if(isset($setts['prefix'])){
      $baseName = $setts['prefix'].$baseName;
    }

    return $baseName.'.'.$ext;
  }

  /**
   * Image Manipulation and Upload Settings
   * @param int $ky Image key for multiple image upload
   */
  private static function imageSettings($ky=null){
    $img = self::$thisFiles;
    $imgName = isset($ky) ? $img['name'][$ky] : $img['name'];
    $imgTmp = isset($ky) ? $img['tmp_name'][$ky] : $img['tmp_name'];
    $ext = strtolower(pathinfo($imgName, PATHINFO_EXTENSION));
    $isCloud = self::$cloudProvider !== null;
    $baseDir = $isCloud ? self::$cloudTempDir : self::$moveTo;

    $finalOut['image']['url'] = false;
    $finalOut['image']['error'] = false;
    $finalOut['copies'] = null;

    // Upload Original Image
    if(isset(self::$settings['ignore_source']) && self::$settings['ignore_source'] === true){
      if(!isset(self::$settings['copies'])){
        $finalOut['image']['error'] = self::$errors->error('file_error');
        DEBUG ? Err::paramsRequiredForUploadSettings('File::upload() settings') : false;
      }
    } else {
      $targetFormat = $ext === 'svg' ? 'svg' : (self::$settings['convert_to'] ?? $ext);
      $name = self::setName(self::$settings, $imgName, $targetFormat);

      if ($isCloud || (isset(self::$settings['mkdir']) && self::$settings['mkdir'] === true)) {
        !is_dir($baseDir) ? mkdir($baseDir, 0777, true) : false;
      } else {
        if(!is_dir($baseDir)){
          if (DEBUG) {
            return Err::notDir($baseDir);
          } else {
            $finalOut['image']['error'] = self::$errors->error('file_error');
          }
        }
      }

      $dir = $baseDir . basename($name);
      if ($isCloud) {
        self::$cloudTempFiles[] = $dir;
      }

      $quality = isset(self::$settings['quality']) && self::$settings['quality'] !=='' ? self::$settings['quality'] : -1;

      if(!$isCloud && file_exists($dir)){
        $finalOut['image']['error'] = self::$errors->error('file_already_exist');
      } else {
        if(self::uploadEachImage($name, $imgTmp, $dir, $quality)){
          if ($isCloud) {
            $key = self::buildCloudKey($name);
            $uploadedUrl = self::putToCloud($dir, $key, null, false);
            $finalOut['image']['url'] = $uploadedUrl ?: null;
            if ($uploadedUrl === false) {
              $finalOut['image']['error'] = self::$errors->error('file_error');
            }
          } else {
            $finalOut['image']['url'] = self::$uploadedTo . $name;
          }
        } else {
          $finalOut['image']['url'] = null;
        }
      }
    }

    // Create and Upload Copies
    if(isset(self::$settings['copies']) && !empty(self::$settings['copies'])){
      $copiesToProcess = self::$settings['copies'];
      if (array_keys($copiesToProcess) !== range(0, count($copiesToProcess) - 1)) {
        self::$settings['copies'] = [$copiesToProcess];
      }

      foreach (self::$settings['copies'] as $key => $copy) {
        $finalOut['copies']['url'][$key] = null;
        $finalOut['copies']['error'] = false;

        if ($ext === 'svg') {
          $gdImage = false;
        } else {
          $gdImage = self::uploadEachImage($imgName, $imgTmp, null, null, true);

          if (!$gdImage) {
            $finalOut['copies']['error'] = true;
            continue;
          }

          $imageInfo = getimagesize($imgTmp);

          if (!$imageInfo) {
            $finalOut['copies']['error'] = true;
            continue;
          }

          [$origWidth, $origHeight] = $imageInfo;
        }

        // Image Resizing
        if ($ext !== 'svg') {
          $newWidth = $origWidth;
          $newHeight = $origHeight;

          if(isset($copy['width']) && $copy['width'] !== ''){
            $ratio = $copy['width'] / $origWidth;
            $newWidth = $copy['width'];
            $newHeight = $origHeight * $ratio;
          }

          if(isset($copy['height']) && $copy['height'] !== ''){
            if($newHeight > $copy['height']){
              $ratio = $copy['height'] / $origHeight;
              $newHeight = $copy['height'];
              $newWidth = $origWidth * $ratio;
            }
          }
        }

        // Image Crop Properties
        $dstX = 0;
        $dstY = 0;
        $srcX = 0;
        $srcY = 0;

        if(isset($copy['crop']) && !empty($copy['crop'])){
          $dstX = $copy['crop']['dx'] ? $copy['crop']['dx'] : 0;
          $dstY = $copy['crop']['dy'] ? $copy['crop']['dy'] : 0;
          $srcX = $copy['crop']['sx'] ? $copy['crop']['sx'] : 0;
          $srcY = $copy['crop']['sy'] ? $copy['crop']['sy'] : 0;
        }

        $nameSize = ($ext === 'svg') ? '.' : ('-'.round($newWidth).'x'.round($newHeight).'.');
        $copyFormat = $ext === 'svg' ? 'svg' : ($copy['convert_to'] ?? $targetFormat);
        $prifix = isset(self::$settings['prefix']) ? self::$settings['prefix'] : '';

        if((isset($copy['rename']) && $copy['rename'] !== '')){
          $newName = ($copy['rename']=='rand' || $copy['rename'] == 'random')
            ? bin2hex(random_bytes(8))
            : $copy['rename'];
          $fileName = $prifix.$newName.$nameSize.$copyFormat;
        } else {
          $fileName = $prifix.pathinfo($imgName, PATHINFO_FILENAME).$nameSize.$copyFormat;
        }

        $copySubDir = isset($copy['dir']) ? trim((string) $copy['dir'], '/') . '/' : '';
        $copyDir = $isCloud
          ? ($baseDir . $copySubDir)
          : (isset($copy['dir']) ? UPLOAD_DIR.$copy['dir'] : UPLOAD_DIR);
        $copyDirWithName = $copyDir.$fileName;

        if ($isCloud) {
          self::$cloudTempFiles[] = $copyDirWithName;
        }

        // SVG copy
        if ($ext === 'svg') {
          $svgContent = file_get_contents($imgTmp);

          $sanitizedSVG = false;
          $conf = defined('CMS_CONFIG') ? CMS_CONFIG : CONFIG;

          if ($conf['SANITIZE_SVG'] === true) {
            $wildcard = $conf['SANITIZE_SVG_ALLOWED_ELEMENTS']
              ? $conf['SANITIZE_SVG_ALLOWED_ELEMENTS']
              : [];

            $sanitizedSVG = esc_svg($svgContent, $wildcard);
          }

          $svgContent = $sanitizedSVG ?: $svgContent;

          !is_dir($copyDir) ? mkdir($copyDir, 0777, true) : false;

          if (file_put_contents($copyDirWithName, $svgContent) !== false) {
            if ($isCloud) {
              $objectKey = self::buildCloudKey($fileName, $copySubDir);
              $uploadedUrl = self::putToCloud($copyDirWithName, $objectKey, 'image/svg+xml', false);
              if ($uploadedUrl !== false) {
                $finalOut['copies']['url'][$key] = $uploadedUrl;
              } else {
                $finalOut['copies']['error'] = true;
              }
            } else {
              $finalOut['copies']['url'][$key] = isset($copy['dir']) ? $copy['dir'].$fileName : $fileName;
            }
          } else {
            $finalOut['copies']['error'] = true;
          }

          continue;
        }

        // Raster copy
        $finalCopy = false;
        if($gdImage){
          $newCopy = imagecreatetruecolor(\intval($newWidth), \intval($newHeight));

          if ($ext === 'png' || $ext === 'webp') {
            imagealphablending($newCopy, false);
            imagesavealpha($newCopy, true);
            imagefill($newCopy, 0, 0, imagecolorallocatealpha($newCopy, 0, 0, 0, 127));
          }

          imagecopyresampled($newCopy, $gdImage, $dstX, $dstY, $srcX, $srcY, \intval($newWidth), \intval($newHeight), $origWidth, $origHeight);
          $qlt = $copy['quality'] ?? 100;

          !is_dir($copyDir) ? mkdir($copyDir, 0777, true) : false;

          if(($ext === 'png' || $ext === 'webp') && \in_array($copyFormat, ['jpg','jpeg'])){
            $bg = imagecreatetruecolor( \intval($newWidth), \intval($newHeight) );
            $white = imagecolorallocate( $bg, 255, 255, 255 );
            imagefill($bg, 0, 0, $white);
            imagecopy( $bg, $newCopy, 0, 0, 0, 0, \intval($newWidth), \intval($newHeight) );
            $newCopy = $bg;
          }

          $finalCopy = self::saveImageResource( $newCopy, $copyDirWithName, $copyFormat, $qlt );
        }

        if($finalCopy){
          if ($isCloud) {
            $objectKey = self::buildCloudKey($fileName, $copySubDir);
            $uploadedUrl = self::putToCloud($copyDirWithName, $objectKey, null, false);
            if ($uploadedUrl !== false) {
              $finalOut['copies']['url'][$key] = $uploadedUrl;
            } else {
              $finalOut['copies']['error'] = true;
            }
          } else {
            $finalOut['copies']['url'][$key] = isset($copy['dir']) ? $copy['dir'].$fileName : $fileName;
          }
        } else {
          $finalOut['copies']['error'] = true;
        }
      }
    }

    return $finalOut;
  }

  /**
   * Document/Font settings and upload
   * Valid Settings (Rename, Prefix, mkdir)
   * @param int $ky File key for multiple file upload
   */
  private static function commonSettings($ky=null){
    $doc = self::$thisFiles;
    $docName = isset($ky) ? $doc['name'][$ky] : $doc['name'];
    $docTmp = isset($ky) ? $doc['tmp_name'][$ky] : $doc['tmp_name'];
    $docFinalName = self::setName(self::$settings, $docName);
    $isCloud = self::$cloudProvider !== null;

    $response = [
      'error' => 1,
      'message' => self::$errors->error('file_error'),
      'uploaded' => null
    ];

    if ($isCloud) {
      $key = self::buildCloudKey($docFinalName);
      $url = self::putToCloud($docTmp, $key, null, true);
      if ($url !== false) {
        return [
          'error' => 0,
          'message' => self::$errors->message('file_upload_success'),
          'uploaded' => $url
        ];
      }
      $response['message'] = self::$errors->error('file_error');
      return $response;
    }

    if(is_dir(self::$moveTo)){
      if(file_exists(self::$moveTo.$docFinalName)){
        $response['message'] = self::$errors->error('file_already_exist');
      } elseif (move_uploaded_file($docTmp, self::$moveTo.$docFinalName)) {
        $response = [
          'error' => 0,
          'message' => self::$errors->message('file_upload_success'),
          'uploaded' => self::$uploadedTo.$docFinalName
        ];
      } else {
        $response['message'] = self::$errors->error('file_error');
      }
    } elseif (isset(self::$settings['mkdir']) && self::$settings['mkdir'] === true){
      mkdir(self::$moveTo, 0777, true);

      if (move_uploaded_file($docTmp, self::$moveTo.$docFinalName)) {
        $response = [
          'error' => 0,
          'message' => self::$errors->message('file_upload_success'),
          'uploaded' => self::$uploadedTo.$docFinalName
        ];
      } else {
        $response['message'] = self::$errors->error('file_error');
      }
    } else {
      if(DEBUG){
        return Err::notDir(self::$moveTo);
      } else {
        $response['message'] = self::$errors->error('file_error');
      }
    }

    return $response;
  }

  // Cloud upload functionality (S3 and R2)
  /**
   * Determine whether settings require local staging/manipulation
   */
  private static function hasManipulationOptions($settings): bool {
    if (!is_array($settings) || empty($settings)) {
      return false;
    }

    $manipulationKeys = [
      'quality',
      'convert_to',
      'copies',
      'ignore_source',
      'crop',
      'width',
      'height',
      'sanitize_svg',
    ];

    foreach ($manipulationKeys as $key) {
      if (!empty($settings[$key])) {
        return true;
      }
    }

    return false;
  }

  /**
  * Core cloud upload runner shared by uploadToS3() and uploadToR2()
  */
  private static function runCloudUpload(string $provider, $files = null, $settings = false) {
    self::$errors = new Lang;
    self::$cloudProvider = $provider;
    self::$response = [];

    $currentFiles = $files !== null ? $files : $_FILES;

    self::$response[0] = [
      'error'    => 1,
      'message'  => self::$errors->message('file_error'),
      'uploaded' => null,
    ];

    if (empty($currentFiles) || !isset($currentFiles['name'])) {
      set_error('error', self::$errors->error('file_error'));
      self::resetCloudState();
      return;
    }

    $baseCfg = $provider === 'r2'
      ? (env('r2') ?? env('storage') ?? [])
      : (env('s3') ?? env('storage') ?? []);

    $overrideCfg = is_array($settings) ? $settings : [];
    self::$cloudConfig = array_merge($baseCfg, $overrideCfg);

    $needsStaging = self::hasManipulationOptions($settings);
    $prefix = self::extractCloudPrefix($settings);

    if ($needsStaging) {
      self::$cloudTempDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'ozz_' . $provider . '_' . bin2hex(random_bytes(8)) . DIRECTORY_SEPARATOR;

      if (!is_dir(self::$cloudTempDir) && !mkdir(self::$cloudTempDir, 0777, true)) {
        self::$response[0]['message'] = self::$errors->error('file_error');
        set_error('error', self::$response[0]['message']);
        self::resetCloudState();
        return self::$response;
      }

      self::$moveTo = self::$cloudTempDir;
    } else {
      self::$cloudTempDir = null;
      self::$moveTo = null;
    }

    self::$uploadedTo = $prefix;
    self::$validator = CONFIG['DEFAULT_FILE_VALIDATION'];
    self::$settings = $settings ?: false;

    try {
      if (is_array($currentFiles['name'])) {
        foreach ($currentFiles['name'] as $key => $value) {
          $singleFile = [
            'name'      => $currentFiles['name'][$key],
            'full_path' => $currentFiles['full_path'][$key] ?? null,
            'type'      => $currentFiles['type'][$key],
            'tmp_name'  => $currentFiles['tmp_name'][$key],
            'error'     => $currentFiles['error'][$key],
            'size'      => $currentFiles['size'][$key],
          ];

          self::$response[$key] = self::proceedToUpload($singleFile, null);
        }
      } else {
        self::$response[0] = self::proceedToUpload($currentFiles, null);
      }
    } finally {
      self::cleanupCloudTemp();
      self::resetCloudState();
    }

    set_error('file_errors', self::$response);
    if (!has_error('error') && !has_error('success')) {
      set_error((self::$response[0]['error'] ? 'error' : 'success'), self::$response[0]['message']);
    }

    return self::$response;
  }

  /**
   * Extract the cloud prefix from settings
   */
  private static function extractCloudPrefix($settings): string {
    if ($settings === false || $settings === null) {
      return '';
    }

    if (is_string($settings)) {
      return trim($settings, '/');
    }

    if (is_array($settings)) {
      $raw = $settings['path'] ?? ($settings['dir'] ?? '');
      return trim((string) $raw, '/');
    }

    return '';
  }

  /**
   * Build the cloud key for the file based on the prefix and file name
   */
  private static function buildCloudKey(string $fileName, ?string $subDir = null): string {
    $parts = array_filter([
      trim(self::$uploadedTo ?? '', '/'),
      trim((string) $subDir, '/'),
      ltrim(str_replace('\\', '/', $fileName), '/'),
    ], fn($v) => $v !== '');

    return implode('/', $parts);
  }

  /**
   * Build the public URL for the uploaded file based on the cloud provider and configuration
   */
  public static function buildCloudUrl(string $key): string {
    $cleanKey = ltrim($key, '/');
    $cfg = self::$cloudConfig;

    if (!empty($cfg['PUBLIC_URL'])) {
      return rtrim($cfg['PUBLIC_URL'], '/') . '/' . $cleanKey;
    }

    if (self::$cloudProvider === 's3') {
      $bucket = $cfg['BUCKET'] ?? '';
      $region = $cfg['REGION'] ?? 'us-east-1';
      return "https://{$bucket}.s3.{$region}.amazonaws.com/{$cleanKey}";
    }

    return $cleanKey;
  }

  /**
   * Create S3Client configured for AWS S3 or Cloudflare R2
   */
  private static function createCloudClient(): \Aws\S3\S3Client {
    $cfg = self::$cloudConfig;
    $isR2 = self::$cloudProvider === 'r2';

    $args = [
      'version'     => 'latest',
      'region'      => $isR2 ? 'auto' : ($cfg['REGION'] ?? 'us-east-1'),
      'credentials' => [
        'key'    => $cfg['ACCESS_KEY'] ?? '',
        'secret' => $cfg['SECRET_KEY'] ?? '',
      ],
    ];

    if ($isR2) {
      $endpoint = rtrim((string) ($cfg['ENDPOINT'] ?? ''), '/');
      if ($endpoint === '') {
        throw new \RuntimeException('Cloudflare R2 endpoint is missing.');
      }
      $args['endpoint'] = $endpoint;
      $args['use_path_style_endpoint'] = (bool) ($cfg['PATH_STYLE'] ?? true);
    } elseif (!empty($cfg['ENDPOINT'])) {
      $args['endpoint'] = rtrim((string) $cfg['ENDPOINT'], '/');
      $args['use_path_style_endpoint'] = (bool) ($cfg['PATH_STYLE'] ?? false);
    }

    return new \Aws\S3\S3Client($args);
  }

  /**
   * Push a stream or local file directly to S3 or R2
   */
  private static function putToCloud(string $sourcePath, string $key, ?string $mimeType = null, bool $streamDirect = false): string|false {
    $cfg = self::$cloudConfig;
    $bucket = $cfg['BUCKET'] ?? '';

    if ($bucket === '' || !is_file($sourcePath)) {
      return false;
    }

    $client = self::createCloudClient();
    $cleanKey = ltrim(str_replace('\\', '/', $key), '/');

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo ? (finfo_file($finfo, $sourcePath) ?: 'application/octet-stream') : 'application/octet-stream';
    $mime = $mimeType ?: $detectedMime;

    $stream = null;
    try {
      $params = [
        'Bucket'      => $bucket,
        'Key'         => $cleanKey,
        'ContentType' => $mime,
      ];

      if ($streamDirect) {
        $stream = fopen($sourcePath, 'rb');
        if ($stream === false) {
          return false;
        }
        $params['Body'] = $stream;
      } else {
        $params['SourceFile'] = $sourcePath;
      }

      if (self::$cloudProvider === 's3' && !empty($cfg['ACL'])) {
        $params['ACL'] = $cfg['ACL'];
      }

      $client->putObject($params);
    } catch (\Throwable $e) {
      if (defined('DEBUG') && DEBUG) {
        set_error('error', $e->getMessage());
      }
      return false;
    } finally {
      if (is_resource($stream)) {
        fclose($stream);
      }
    }

    return $cleanKey;
  }

  private static function cleanupCloudTemp(): void {
    foreach (self::$cloudTempFiles as $file) {
      if (is_file($file)) {
        @unlink($file);
      }
    }
    self::$cloudTempFiles = [];

    if (self::$cloudTempDir && is_dir(self::$cloudTempDir)) {
      self::delete_dir(self::$cloudTempDir);
    }
    self::$cloudTempDir = null;
  }

  private static function resetCloudState(): void {
    self::$cloudProvider = null;
    self::$cloudConfig = [];
    self::$moveTo = null;
    self::$uploadedTo = null;
  }

  /**
   * Delete one or more objects from S3 or R2
   * @param string $provider 's3' | 'r2'
   * @param string|array $key
   * @param mixed $settings
   * @return bool
   */
  private static function deleteFromCloud(string $provider, $key, $settings = false): bool {
    self::$errors = new Lang;
    self::$cloudProvider = $provider;

    $baseCfg = $provider === 'r2'
      ? (env('r2') ?? env('storage') ?? [])
      : (env('s3') ?? env('storage') ?? []);

    $overrideCfg = is_array($settings) ? $settings : [];
    self::$cloudConfig = array_merge($baseCfg, $overrideCfg);

    $bucket = self::$cloudConfig['BUCKET'] ?? '';
    if ($bucket === '') {
      set_error('error', self::$errors->error('file_not_deleted'));
      self::resetCloudState();
      return false;
    }

    $rawKeys = is_array($key) ? $key : [$key];
    $keys = [];
    foreach ($rawKeys as $item) {
      if (!is_string($item) || trim($item) === '') {
        continue;
      }
      $keys[] = self::normalizeCloudKey($item, self::$cloudConfig);
    }
    $keys = array_values(array_unique($keys));

    if (empty($keys)) {
      set_error('error', self::$errors->error('file_not_deleted'));
      self::resetCloudState();
      return false;
    }

    try {
      $client = self::createCloudClient();

      if (count($keys) === 1) {
        $client->deleteObject([
          'Bucket' => $bucket,
          'Key'    => $keys[0],
        ]);
      } else {
        // Batch delete (up to 1000 keys per request)
        foreach (array_chunk($keys, 1000) as $chunk) {
          $objects = array_map(fn($k) => ['Key' => $k], $chunk);
          $client->deleteObjects([
            'Bucket' => $bucket,
            'Delete' => [
              'Objects' => $objects,
              'Quiet'   => true,
            ],
          ]);
        }
      }

      set_error('success', trans('file_deleted_success'));
      return true;
    } catch (\Throwable $e) {
      if (defined('DEBUG') && DEBUG) {
        set_error('error', $e->getMessage());
      } else {
        set_error('error', self::$errors->error('file_not_deleted'));
      }
      return false;
    } finally {
      self::resetCloudState();
    }
  }

  /**
   * Convert a key or public URL into a clean bucket object key
   */
  private static function normalizeCloudKey(string $value, array $cfg): string
  {
    $trimmed = trim($value);

    if (!empty($cfg['public_url'])) {
      $publicBase = rtrim((string) $cfg['public_url'], '/') . '/';
      if (str_starts_with($trimmed, $publicBase)) {
        $trimmed = substr($trimmed, strlen($publicBase));
      }
    }

    // Also handle standard S3 virtual-hosted URLs if passed
    if (preg_match('#^https?://[^/]+/(.+)$#', $trimmed, $matches)) {
      $trimmed = $matches[1];
    }

    return ltrim(str_replace('\\', '/', parse_url($trimmed, PHP_URL_PATH) ?: $trimmed), '/');
  }

}