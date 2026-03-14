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

    // --- JOOMLA HOOKS ---

    public function onAfterInitialise()
    {
        $app = Factory::getApplication();
        if (!$app->isClient('administrator')) return;

        if ($app->input->get('clearWebp') === '1') {
            $count = $this->clearWebpFiles();
            $app->enqueueMessage("Deep Clean abgeschlossen: $count WebP-Dateien entfernt.", 'message');
            $app->redirect('index.php?option=com_plugins&view=plugins');
        }
    }

    public function onAfterRender() 
    {
        $app = Factory::getApplication();
        if ($app->isClient('administrator') || $app->isClient('cli')) return;

        $body = $app->getBody();
        if (empty($body)) return;

        // Use a callback for cleaner logic flow
        $regex = '/(src|href|data-thumb|url)\s*[=:]\s*(["\'(])([^"\'\)]+\.(jpe?g|png))\2/i';
        $app->setBody(preg_replace_callback($regex, [$this, 'replaceImageMatch'], $body));
    }

    // --- REPLACEMENT LOGIC ---

    /**
     * This handles an individual regex match. 
     * Smaller, focused, and easier to debug.
     */
    private function replaceImageMatch($matches)
    {
        $fullMatch = $matches[0];
        $originalUrl = $matches[3];

        if (strpos($originalUrl, $this->cacheDir) !== false) return $fullMatch;

        $localRelPath = $this->resolveLocalPath($originalUrl);
        $fullSourcePath = JPATH_SITE . '/' . $localRelPath;

        if (!file_exists($fullSourcePath)) return $fullMatch;

        $webpRelPath = $this->generateWebpPath($localRelPath);
        $fullWebpPath = JPATH_SITE . '/' . $webpRelPath;

        // Ensure file exists or create it
        if (!file_exists($fullWebpPath)) {
            $success = $this->processImage(
                $fullSourcePath, 
                $fullWebpPath, 
                (int) $this->params->get('max_width', 1280), 
                (int) $this->params->get('quality', 80)
            );

            if (!$success) {
                if ($this->params->get('debug_mode')) $this->logError("Fehler: " . $localRelPath);
                return $fullMatch;
            }
        }

        return str_replace($originalUrl, Uri::base(true) . '/' . $webpRelPath, $fullMatch);
    }

    // --- PURE HELPER FUNCTIONS (Very easy to test) ---

    /**
     * Converts a URL/URI to a local relative path.
     */
    public function resolveLocalPath($url)
    {
        $path = ltrim(parse_url($url, PHP_URL_PATH), '/');
        $base = trim(Uri::base(true), '/');
        
        if ($base && strpos($path, $base . '/') === 0) {
            $path = substr($path, strlen($base) + 1);
        }
        return $path;
    }

    /**
     * Creates the destination path string for the WebP file.
     */
    public function generateWebpPath($localRelPath)
    {
        $internalPath = str_replace('images/', '', $localRelPath);
        return $this->cacheDir . '/' . preg_replace('/\.(jpe?g|png)$/i', '.webp', $internalPath);
    }

    // --- IMAGE PROCESSING ENGINE ---

    private function processImage($source, $destination, $maxWidth, $quality) 
    {
        $dir = dirname($destination);
        if (!is_dir($dir) && !Folder::create($dir)) return false;
        
        $info = getimagesize($source);
        if (!$info) return false;

        $img = $this->createImageResource($source, $info['mime']);
        if (!$img) return false;

        $img = $this->handleOrientation($img, $source, $info['mime']);
        $img = $this->handleTransparency($img, $info['mime']);

        $w = imagesx($img);
        if ($w > $maxWidth) {
            $img = $this->resizeImage($img, $maxWidth);
        }

        $success = imagewebp($img, $destination, $quality);
        imagedestroy($img);
        
        return $success;
    }

    private function createImageResource($source, $mime)
    {
        return ($mime == 'image/jpeg') ? imagecreatefromjpeg($source) : imagecreatefrompng($source);
    }

    private function handleOrientation($img, $source, $mime)
    {
        if ($mime !== 'image/jpeg' || !function_exists('exif_read_data')) return $img;

        $exif = @exif_read_data($source);
        if (empty($exif['Orientation'])) return $img;

        switch ($exif['Orientation']) {
            case 3: return imagerotate($img, 180, 0);
            case 6: return imagerotate($img, -90, 0);
            case 8: return imagerotate($img, 90, 0);
        }
        return $img;
    }

    private function handleTransparency($img, $mime)
    {
        if ($mime == 'image/png') {
            imagepalettetotruecolor($img);
            imagealphablending($img, true);
            imagesavealpha($img, true);
        }
        return $img;
    }

    private function resizeImage($img, $maxWidth)
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $newH = floor($h * ($maxWidth / $w));
        
        $tmp = imagecreatetruecolor($maxWidth, $newH);
        imagealphablending($tmp, false);
        imagesavealpha($tmp, true);
        imagecopyresampled($tmp, $img, 0, 0, 0, 0, $maxWidth, $newH, $w, $h);
        
        imagedestroy($img); // Free old resource
        return $tmp;
    }

    // --- SYSTEM UTILITIES ---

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

        $count = count(Folder::files($path, '\.webp$', true, true));
        if ($count > 0) {
            Factory::getApplication()->enqueueMessage("📊 <strong>WebP Optimizer:</strong> $count Bilder im Cache.", 'info');
        }
    }

    private function logError($message) 
    {
        Log::add($message, Log::ERROR, 'plg_system_webpconverter');
    }
}