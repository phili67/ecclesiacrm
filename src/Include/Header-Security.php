<?php

/*
 * To change this license header, choose License Headers in Project Properties.
 * To change this template file, choose Tools | Templates
 * and open the template in the editor.
 */

use EcclesiaCRM\dto\SystemURLs;
use EcclesiaCRM\dto\SystemConfig;

$actual_link = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://$_SERVER[HTTP_HOST]";

$csp = array(
    "default-src 'self'",
    "script-src 'self' 'unsafe-eval' 'nonce-".SystemURLs::getCSPNonce()."' sidecar.gitter.im browser-update.org maps.googleapis.com www.bing.com  dev.virtualearth.net t.ssl.ak.dynamic.tiles.virtualearth.net cdnjs.cloudflare.com meet.jit.si 8x8.vc", /*'nonce-".SystemURLs::getCSPNonce()."' // replacement of : 'unsafe-inline' */
    "object-src 'self' 'nonce-".SystemURLs::getCSPNonce()."'",
    "style-src 'self' 'unsafe-inline' fonts.googleapis.com www.bing.com r.bing.com",
    "img-src 'self' 'nonce-".SystemURLs::getCSPNonce()."' www.google.com maps.gstatic.com maps.googleapis.com r.bing.com a.tile.openstreetmap.org b.tile.openstreetmap.org c.tile.openstreetmap.org www.bing.com t.ssl.ak.dynamic.tiles.virtualearth.net data:",
    "media-src 'self' https:",
    "script-src-elem 'self' 'unsafe-inline' ",
    "frame-src 'self' www.youtube.com www.youtube-nocookie.com 8x8.vc",
    "font-src 'self' fonts.gstatic.com",
    "connect-src 'self' ibibles.net www.bing.com  nominatim.openstreetmap.org cke4.ckeditor.com maps.googleapis.com",
    "report-uri ".$actual_link.SystemURLs::getRootPath()."/api/system/csp-report"
);
if (!empty(SystemConfig::getValue("sCollaboraURL"))) {
    $csp = array_map(function ($directive) {
        return str_starts_with($directive, "frame-src") ? $directive . " " . rtrim(SystemConfig::getValue("sCollaboraURL"), "/") : $directive;
    }, $csp);
}
if (SystemConfig::getBooleanValue("bHSTSEnable")) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy-Report-Only:".join(";", $csp));
header("Access-Control-Allow-Origin: *");
