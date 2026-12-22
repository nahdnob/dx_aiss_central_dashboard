<?php

/*
 | Peta path share Windows → folder mount di Linux (dipakai saat jalan di Docker).
 | Format env NETWORK_PATH_MAP:  \\HOST\Share=/mnt/folder;\\HOST2\Share=/mnt/folder2
 | Kosong = tidak ada terjemahan (perilaku lama, mis. di Laragon).
 */

$map = [];

foreach (array_filter(explode(';', (string) env('NETWORK_PATH_MAP', ''))) as $pair) {
    [$from, $to] = array_pad(explode('=', $pair, 2), 2, null);

    if ($from !== null && $to !== null && trim($from) !== '' && trim($to) !== '') {
        $map[trim($from)] = trim($to);
    }
}

return [
    'map' => $map,
];
