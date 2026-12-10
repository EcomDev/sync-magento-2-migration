<?php
/**
 * Copyright © EcomDev B.V. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace EcomDev\MagentoMigration;


class CsvReader
{
    public function readFile(string $fileName, bool $decodeData = false): iterable
    {
        if (!file_exists($fileName)) {
            return;
        }

        $reader = new \SplFileObject($fileName, 'r');

        $headers = $reader->fgetcsv(',', '"', '');

        while ($row = $reader->fgetcsv(',', '"', '')) {
            if (count($row) < count($headers)) {
                continue;
            }
            if($decodeData) {
                $row = array_map('base64_decode', $row);
            }
            $item =  array_combine($headers, $row);
            yield $item;
        }
    }
}
