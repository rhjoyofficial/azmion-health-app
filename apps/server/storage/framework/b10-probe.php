<?php
// B10 probe (not committed): the largest WebP GD writes for noise, with and without noise in the alpha.
function noise(int $w, int $h, bool $alpha) {
    $im = imagecreatetruecolor($w, $h);
    imagealphablending($im, false); imagesavealpha($im, true);
    for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) {
        imagesetpixel($im, $x, $y, imagecolorallocatealpha($im, random_int(0,255), random_int(0,255), random_int(0,255), $alpha ? random_int(0,127) : 0));
    }
    return $im;
}
foreach ([[256,256],[512,384]] as [$w,$h]) foreach ([false,true] as $alpha) {
    $im = noise($w,$h,$alpha);
    foreach ([80,60,40] as $q) {
        ob_start(); imagewebp($im, null, $q); $b = ob_get_clean();
        printf("%dx%d alpha=%d q=%d bytes=%d per_pixel=%.3f\n", $w,$h,$alpha,$q,strlen($b),strlen($b)/($w*$h));
    }
}
// native memory of one encode (process high-water mark), 2048x2048 noise with alpha
$status = fn (string $k) => preg_match('/'.$k.':\s+(\d+) kB/', file_get_contents('/proc/self/status'), $m) ? $m[1]/1024 : -1;
foreach ([false, true] as $alpha) {
    $tile = noise(256,256,$alpha);
    $im = imagecreatetruecolor(2048,2048); imagealphablending($im,false); imagesavealpha($im,true);
    for ($y=0;$y<2048;$y+=256) for ($x=0;$x<2048;$x+=256) imagecopy($im,$tile,$x,$y,0,0,256,256);
    @file_put_contents('/proc/self/clear_refs','5');
    $rss = $status('VmRSS'); memory_reset_peak_usage(); $php = memory_get_usage();
    ob_start(); imagewebp($im, null, 80); $b = ob_get_clean();
    printf("2048x2048 alpha=%d: file=%.1f MB (%.3f B/px) php_peak=%.1f MB (%.2f B/px) process_delta=%.1f MB (%.2f B/px)\n", $alpha, strlen($b)/1048576, strlen($b)/(2048*2048),
        (memory_get_peak_usage()-$php)/1048576, (memory_get_peak_usage()-$php)/(2048*2048), $status('VmHWM')-$rss, ($status('VmHWM')-$rss)*1048576/(2048*2048));
    unset($im, $b);
}
print_r(array_intersect_key(gd_info(), array_flip(['GD Version','WebP Support','AVIF Support','JPEG Support','PNG Support'])));
echo PHP_VERSION, ' memory_limit=', ini_get('memory_limit'), "\n";
