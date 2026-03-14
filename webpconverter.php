<?php
/**
 * @package      Joomla.Plugin
 * @subpackage   System.Webpconverter
 * @author       Christian Adamini - adamini@gmx.de
 * @copyright    Copyright (C) 2026 Christian Adamini. Alle Rechte vorbehalten.
 * @license      GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Filesystem\Folder;
use Joomla\CMS\Filesystem\File;
use Joomla\CMS\Log\Log;

class PlgSystemWebpconverter extends CMSPlugin 
{
    private $cacheDir = 'images/webp_cache';

    /**
     * Handles administrative actions (like cache clearing) early in the execution cycle.
     */
    public function onAfterInitialise()
    {
        $app = Factory::getApplication();
        if (!$app->isClient('administrator')) {
            return;
        }

        $input = $app->input;
        if ($input->get('clearWebp') === '1') {
            $count = $this->clearWebpFiles();
            $app->enqueueMessage("Deep Clean abgeschlossen: $count WebP-Dateien entfernt.", 'message');
            $app->redirect('index.php?option=com_plugins&view=plugins');
        }
    }

    /**
     * Checks requirements and displays stats in the backend.
     */
    public function onAfterDispatch() 
    {
        $app = Factory::getApplication();
        if (!$app->isClient('administrator')) {
            return;
        }

        if (!extension_loaded('gd') || !function_exists('imagewebp')) {
            $app->enqueueMessage('<strong>WebP Converter:</strong> GD Library Support fehlt.', 'warning');
        }

        if ($app->input->get('option') === 'com_plugins' && !$app->input->get('task')) {
            $this->displayStats();
        }
    }

    /**
     * The main conversion logic that intercepts the page HTML.
     */
    public function onAfterRender() 
    {
        $app = Factory::getApplication();
        if ($app->isClient('administrator') || $app->isClient('cli')) {
            return;
        }

        $body = $app->getBody();
        if (empty($body)) {
            return;
        }

        $maxWidth = (int) $this->params->get('max_width', 1280);
        $quality  = (int) $this->params->get('quality', 80);
        $debug    = (bool) $this->params->get('debug_mode', 0);

        // Optimized Regex: handles src, href, data-thumb, and url()
        $regex = '/(src|href|data-thumb|url)\s*[=:]\s*(["\'(])([^"\'\)]+\.(jpe?g|png))\2/i';
        
        $newBody = preg_replace_callback($regex, function($matches) use ($maxWidth, $quality, $debug) {
            $fullMatch = $matches[0];
            $imagePath = $matches[3];

            // Skip if already in cache
            if (strpos($imagePath, $this->cacheDir) !== false) {
                return $fullMatch;
            }

            // Resolve path
            $localRelPath = ltrim(parse_url($imagePath, PHP_URL_PATH), '/');
            $baseFolder   = trim(Uri::base(true), '/');
            
            if ($baseFolder && strpos($localRelPath, $baseFolder . '/') === 0) {
                $localRelPath = substr($localRelPath, strlen($baseFolder) + 1);
            }

            $fullPath = JPATH_SITE . '/' . $localRelPath;

            if (file_exists($fullPath)) {
                $pathInsideImages = str_replace('images/', '', $localRelPath);
                $webpRelPath      = $this->cacheDir . '/' . preg_replace('/\.(jpe?g|png)$/i', '.webp', $pathInsideImages);
                $webpFullPath     = JPATH_SITE . '/' . $webpRelPath;

                if (!file_exists($webpFullPath)) {
                    if (!$this->processImage($fullPath, $webpFullPath, $maxWidth, $quality)) {
                        if ($debug) $this->logError("Konvertierungsfehler: " . $localRelPath);
                        return $fullMatch;
                    }
                }

                $newUrl = Uri::base(true) . '/' . $webpRelPath;
                return str_replace($imagePath, $newUrl, $fullMatch);
            }

            return $fullMatch;
        }, $body);

        $app->setBody($newBody);
    }

    private function processImage($source, $destination, $maxWidth, $quality) 
    {
        $dir = dirname($destination);
        if (!is_dir($dir) && !Folder::create($dir)) {
            return false;
        }
        
        $info = getimagesize($source);
        if (!$info) return false;

        $img = ($info['mime'] == 'image/jpeg') ? imagecreatefromjpeg($source) : imagecreatefrompng($source);
        if (!$img) return false;

        // Correct orientation for JPEG
        if ($info['mime'] == 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($source);
            if (!empty($exif['Orientation'])) {
                switch ($exif['Orientation']) {
                    case 3: $img = imagerotate($img, 180, 0); break;
                    case 6: $img = imagerotate($img, -90, 0); break;
                    case 8: $img = imagerotate($img, 90, 0); break;
                }
            }
        }

        // Handle PNG transparency
        if ($info['mime'] == 'image/png') {
            imagepalettetotruecolor($img);
            imagealphablending($img, true);
            imagesavealpha($img, true);
        }

        $w = imagesx($img);
        if ($w > $maxWidth) {
            $h = imagesy($img);
            $newH = floor($h * ($maxWidth / $w));
            $tmp = imagecreatetruecolor($maxWidth, $newH);
            imagealphablending($tmp, false);
            imagesavealpha($tmp, true);
            imagecopyresampled($tmp, $img, 0, 0, 0, 0, $maxWidth, $newH, $w, $h);
            $success = imagewebp($tmp, $destination, $quality);
            imagedestroy($tmp);
        } else {
            $success = imagewebp($img, $destination, $quality);
        }

        imagedestroy($img);
        return $success;
    }

    private function clearWebpFiles() 
    {
        $cachePath = JPATH_SITE . '/' . $this->cacheDir;
        $fileCount = 0;

        if (is_dir($cachePath)) {
            $files = Folder::files($cachePath, '\.webp$', true, true);
            $fileCount = count($files);
            Folder::delete($cachePath);
        }

        return $fileCount;
    }

    private function displayStats() 
    {
        $path = JPATH_SITE . '/' . $this->cacheDir;
        if (!is_dir($path)) return;

        $files = Folder::files($path, '\.webp$', true, true);
        $count = count($files);

        if ($count > 0) {
            Factory::getApplication()->enqueueMessage("📊 <strong>WebP Optimizer:</strong> $count Bilder im Cache.", 'info');
        }
    }

    private function logError($message) 
    {
        Log::add($message, Log::ERROR, 'plg_system_webpconverter');
    }
}