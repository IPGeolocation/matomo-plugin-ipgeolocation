<?php

return [
    // files the plugin keeps in the default database folder are not part of Matomo, so the System Check
    // should not list them as files to delete. The plugin creates no subfolders, and every pattern ends in
    // a fixed name or extension, so a stray script in this folder is still reported.
    'fileintegrity.ignore' => Piwik\DI::add([
        'misc/ipgeolocation/*.mmdb',
        'misc/ipgeolocation/.update.lock',
        'misc/ipgeolocation/.download-*.zip',
        'misc/ipgeolocation/.download-*.part',
    ]),
];
