<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Illuminate\Http\UploadedFile;
use Imagick;
use ImagickPixel;
use SplFileInfo;

/**
 * Pictures for the avatar tests, made with Imagick, which the package requires through
 * `studeo/images`.
 */
final class AvatarPictures
{
    public static function bytes(int $width = 300, int $height = 200, string $format = 'png'): string
    {
        $image = new Imagick;
        $image->newImage($width, $height, new ImagickPixel('rgb(200, 30, 30)'));
        $image->setImageFormat($format);

        return $image->getImageBlob();
    }

    public static function file(int $width = 300, int $height = 200, string $format = 'png'): SplFileInfo
    {
        $path = sys_get_temp_dir().'/identity-avatar-'.bin2hex(random_bytes(6)).'.'.$format;
        file_put_contents($path, self::bytes($width, $height, $format));

        return new SplFileInfo($path);
    }

    public static function upload(int $width = 300, int $height = 200): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('avatar.png', self::bytes($width, $height));
    }

    public static function notAPicture(): SplFileInfo
    {
        $path = sys_get_temp_dir().'/identity-avatar-'.bin2hex(random_bytes(6)).'.txt';
        file_put_contents($path, 'this is not a picture');

        return new SplFileInfo($path);
    }
}
