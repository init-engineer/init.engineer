<?php

use App\Domains\Social\Services\Image\ImagesGenerator;

require __DIR__.'/../vendor/autoload.php';

$missing = [];
foreach (ImagesGenerator::FONTS as $font => $filename) {
    if (!ImagesGenerator::usableFont(__DIR__.'/../public/fonts/'.$filename)) {
        $missing[] = $font;
    }
}
foreach (['devotion-bg', 'qrcode', 'fragmented_background', 'fragmented_people', 'fragmented_wolf', 'fragmented_background_arrow'] as $asset) {
    if (!function_exists('imagecreatefrompng') || !@imagecreatefrompng(__DIR__.'/../public/img/frontend/cards/'.$asset.'.png')) {
        $missing[] = $asset;
    }
}
if (!function_exists('imagejpeg')) {
    $missing[] = 'GD JPEG';
}
if ($missing) {
    fwrite(STDERR, '投稿素材缺失或無法載入，請檢查 GD、字型授權與部署檔案。'.implode(', ', $missing).PHP_EOL);
    exit(1);
}
echo '投稿字型與主題圖片可載入。'.PHP_EOL;
