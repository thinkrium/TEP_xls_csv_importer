<?php

namespace Drupal\thinkrium_importer\Service;

final class Reader {

  private const MAX_FILE_SIZE = 5242880;
  private const MAX_XML_SIZE = 4194304;
  private const MAX_ARCHIVE_SIZE = 12582912;
  private const MAX_ROWS = 2001;
  private const MAX_COLUMNS = 100;
  private const MAX_CELL_SIZE = 32000;
  private const MAX_DATA_SIZE = 2097152;

  private const NS_MAIN =
    'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

  private const NS_REL =
    'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

  private const NS_PACKAGE =
    'http://schemas.openxmlformats.org/package/2006/relationships';

  public static function read(
    string $path,
    string $extension
  ): array {

    $extension = strtolower($extension);

    if (!in_array($extension, ['csv', 'xlsx'], TRUE)) {
      throw new \RuntimeException('Unsupported file extension.');
    }

    $realPath = \Drupal::service('file_system')->realpath($path);

    if (!$realPath || !is_file($realPath) || !is_readable($realPath)) {
      throw new \RuntimeException('Spreadsheet file is not accessible.');
    }

    $size = filesize($realPath);

    if (!$size || $size > self::MAX_FILE_SIZE) {
      throw new \RuntimeException('Invalid spreadsheet file size.');
    }

    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($realPath);

    if ($extension === 'csv') {

      if (!in_array($mime, [
        'text/plain',
        'text/csv',
        'text/tab-separated-values',
        'application/csv',
      ], TRUE)) {
        throw new \RuntimeException('Invalid CSV MIME type.');
      }

      return self::readCsv($realPath);
    }

    if (!in_array($mime, [
      'application/zip',
      'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ], TRUE)) {
      throw new \RuntimeException('Invalid XLSX MIME type.');
    }

    return self::readXlsx($realPath);
  }

  private static function readCsv(string $path): array {

    $file = fopen($path, 'rb');

    if (!$file) {
      throw new \RuntimeException('Cannot open CSV file.');
    }

    $rows = [];
    $totalBytes = 0;

    try {

      $sample = fgets($file);
      rewind($file);

      $delimiter = ',';
      $best = 0;

      foreach ([',', ';', "\t"] as $candidate) {

        $count = count(
          str_getcsv($sample ?: '', $candidate, '"', '')
        );

        if ($count > $best) {
          $best = $count;
          $delimiter = $candidate;
        }
      }

      while (
        ($row = fgetcsv($file, 0, $delimiter, '"', '')) !== FALSE
      ) {

        if (!$rows && isset($row[0])) {
          $row[0] = preg_replace(
            '/^\xEF\xBB\xBF/',
            '',
            (string) $row[0]
          );
        }

        self::append($rows, $row, $totalBytes);
      }

    }
    finally {
      fclose($file);
    }

    return $rows;
  }

  private static function readXlsx(string $path): array {

    if (
      !class_exists(\ZipArchive::class) ||
      !function_exists('simplexml_load_string')
    ) {
      throw new \RuntimeException(
        'XLSX requires PHP ZIP and SimpleXML extensions.'
      );
    }

    $zip = new \ZipArchive();

    $result = $zip->open($path, \ZipArchive::RDONLY);

    if ($result !== TRUE) {
      throw new \RuntimeException(
        'Invalid XLSX archive. ZIP error: ' . $result
      );
    }

    try {

      self::validateArchive($zip);

      $strings = self::readSharedStrings($zip);
      $dateStyles = self::dateStyles($zip);
      $book = self::readXml($zip, 'xl/workbook.xml');
      $book->registerXPathNamespace('x', self::NS_MAIN);
      $properties = $book->xpath('/x:workbook/x:workbookPr');
      $date1904 = isset($properties[0]) && in_array((string) $properties[0]['date1904'], ['1', 'true'], TRUE);

      $worksheet = self::findWorksheet($zip);

      $doc = self::readXml($zip, $worksheet);

      $doc->registerXPathNamespace('x', self::NS_MAIN);

      $sheetRows = $doc->xpath(
        '/x:worksheet/x:sheetData/x:row'
      );

      if (!$sheetRows) {
        throw new \RuntimeException(
          'No worksheet rows found in ' . $worksheet
        );
      }

      $rows = [];
      $totalBytes = 0;
      $cellCount = 0;

      foreach ($sheetRows as $rowNode) {

        $rowNode->registerXPathNamespace('x', self::NS_MAIN);

        $cells = $rowNode->xpath('./x:c');

        if (!$cells) {
          continue;
        }

        $row = [];

        foreach ($cells as $cell) {

          $attributes = $cell->attributes();

          $reference = (string) ($attributes['r'] ?? '');
          $type = (string) ($attributes['t'] ?? '');

          $index = self::columnIndex($reference);

          if (array_key_exists($index, $row)) {
            throw new \RuntimeException(
              'Duplicate worksheet cell reference.'
            );
          }

          $value = self::readCell(
            $cell,
            $type,
            $strings,
            $reference
          );

          $style = (int) ($attributes['s'] ?? 0);
          if (($type === '' || $type === 'n') && $value !== '' && isset($dateStyles[$style])) {
            $value = self::excelDate($value, $date1904, $dateStyles[$style]);
          }
          $row[$index] = $value;
          $cellCount++;
        }

        if ($row) {

          $filled = array_fill(
            0,
            max(array_keys($row)) + 1,
            ''
          );

          $filled = array_replace($filled, $row);

          self::append($rows, $filled, $totalBytes);
        }
      }

      \Drupal::logger('thinkrium_importer')->notice(
        'XLSX analysis: @rows rows, @cells cells, @strings shared strings.',
        [
          '@rows' => count($rows),
          '@cells' => $cellCount,
          '@strings' => count($strings),
        ]
      );

      if (!$rows) {
        throw new \RuntimeException(
          'Worksheet contains no readable cell values.'
        );
      }

      return $rows;

    }
    finally {
      $zip->close();
    }
  }

  private static function validateArchive(
    \ZipArchive $zip
  ): void {

    if ($zip->numFiles > 256) {
      throw new \RuntimeException(
        'Too many archive entries.'
      );
    }

    $total = 0;
    $names = [];

    for ($i = 0; $i < $zip->numFiles; $i++) {

      $entry = $zip->statIndex($i);

      if (!$entry) {
        throw new \RuntimeException(
          'Invalid archive entry.'
        );
      }

      $name = $entry['name'];
      $size = (int) $entry['size'];
      $compressed = (int) $entry['comp_size'];

      if (
        isset($names[$name]) ||
        str_contains($name, '\\') ||
        str_starts_with($name, '/') ||
        preg_match('~(^|/)\.\.(/|$)~', $name)
      ) {
        throw new \RuntimeException(
          'Unsafe archive entry.'
        );
      }

      $total += $size;

      if (
        $size > self::MAX_XML_SIZE ||
        $total > self::MAX_ARCHIVE_SIZE
      ) {
        throw new \RuntimeException(
          'Archive resource limit exceeded.'
        );
      }

      if (
        $size > 1048576 &&
        $size > 200 * max(1, $compressed)
      ) {
        throw new \RuntimeException(
          'Unsafe archive compression ratio.'
        );
      }

      $names[$name] = TRUE;
    }
  }

  private static function readXml(
    \ZipArchive $zip,
    string $name,
    bool $optional = FALSE
  ): ?\SimpleXMLElement {

    $stat = $zip->statName($name);

    if (!$stat && $optional) {
      return NULL;
    }

    if (!$stat || $stat['size'] > self::MAX_XML_SIZE) {
      throw new \RuntimeException(
        'Missing or oversized workbook component: ' . $name
      );
    }

    $raw = $zip->getFromName(
      $name,
      self::MAX_XML_SIZE + 1
    );

    if (
      $raw === FALSE ||
      strlen($raw) > self::MAX_XML_SIZE ||
      strlen($raw) !== (int) $stat['size'] ||
      !mb_check_encoding($raw, 'UTF-8') ||
      str_contains($raw, "\0") ||
      stripos($raw, '<!DOCTYPE') !== FALSE ||
      stripos($raw, '<!ENTITY') !== FALSE
    ) {
      throw new \RuntimeException(
        'Unsafe workbook XML.'
      );
    }

    $doc = simplexml_load_string(
      $raw,
      'SimpleXMLElement',
      LIBXML_NONET |
      LIBXML_NOERROR |
      LIBXML_NOWARNING
    );

    if ($doc === FALSE) {
      throw new \RuntimeException(
        'Invalid workbook XML: ' . $name
      );
    }

    return $doc;
  }

  private static function findWorksheet(
    \ZipArchive $zip
  ): string {

    $book = self::readXml(
      $zip,
      'xl/workbook.xml'
    );

    $book->registerXPathNamespace(
      'x',
      self::NS_MAIN
    );

    $sheets = $book->xpath(
      '/x:workbook/x:sheets/x:sheet'
    );

    if (!$sheets || !isset($sheets[0])) {
      throw new \RuntimeException(
        'No worksheets found in workbook.'
      );
    }

    $attributes = $sheets[0]->attributes(
      self::NS_REL
    );

    $rid = (string) ($attributes['id'] ?? '');

    if ($rid === '') {
      throw new \RuntimeException(
        'Worksheet relationship ID missing.'
      );
    }

    $rels = self::readXml(
      $zip,
      'xl/_rels/workbook.xml.rels'
    );

    $rels->registerXPathNamespace(
      'r',
      self::NS_PACKAGE
    );

    $relationships = $rels->xpath(
      '/r:Relationships/r:Relationship'
    );

    if (!$relationships) {
      throw new \RuntimeException(
        'Workbook relationships missing.'
      );
    }

    foreach ($relationships as $relationship) {

      $attr = $relationship->attributes();

      if ((string) ($attr['Id'] ?? '') !== $rid) {
        continue;
      }

      $mode = (string) ($attr['TargetMode'] ?? '');

      if ($mode !== '' && $mode !== 'Internal') {
        throw new \RuntimeException(
          'External worksheet relationships are prohibited.'
        );
      }

      if (
        (string) ($attr['Type'] ?? '') !==
        self::NS_REL . '/worksheet'
      ) {
        throw new \RuntimeException(
          'Unsupported worksheet relationship type.'
        );
      }

      $target = (string) ($attr['Target'] ?? '');

      $name = str_starts_with($target, '/')
        ? ltrim($target, '/')
        : 'xl/' . $target;

      if (
        !preg_match(
          '~^xl/worksheets/[a-zA-Z0-9_.-]+\.xml$~D',
          $name
        )
      ) {
        throw new \RuntimeException(
          'Unsupported worksheet path.'
        );
      }

      return $name;
    }

    throw new \RuntimeException(
      'Worksheet relationship could not be resolved.'
    );
  }

  private static function readSharedStrings(
    \ZipArchive $zip
  ): array {

    $doc = self::readXml(
      $zip,
      'xl/sharedStrings.xml',
      TRUE
    );

    if ($doc === NULL) {
      return [];
    }

    $doc->registerXPathNamespace(
      'x',
      self::NS_MAIN
    );

    $items = $doc->xpath('/x:sst/x:si');

    $strings = [];

    foreach ($items ?: [] as $item) {

      $item->registerXPathNamespace(
        'x',
        self::NS_MAIN
      );

      $parts = $item->xpath(
        './x:t | ./x:r/x:t'
      );

      $value = '';

      foreach ($parts ?: [] as $part) {
        $value .= (string) $part;
      }

      if (
        count($strings) >= 200000 ||
        strlen($value) > self::MAX_CELL_SIZE
      ) {
        throw new \RuntimeException(
          'Shared string limit exceeded.'
        );
      }

      $strings[] = $value;
    }

    return $strings;
  }

  /** Identifies calendar date formats, excluding time-only and duration formats. */
  private static function dateStyles(\ZipArchive $zip): array {
    $doc = self::readXml($zip, 'xl/styles.xml', TRUE);
    if ($doc === NULL) {
      return [];
    }
    $doc->registerXPathNamespace('x', self::NS_MAIN);
    $custom = [];
    foreach ($doc->xpath('/x:styleSheet/x:numFmts/x:numFmt') ?: [] as $format) {
      $custom[(int) $format['numFmtId']] = (string) $format['formatCode'];
    }
    $styles = [];
    foreach ($doc->xpath('/x:styleSheet/x:cellXfs/x:xf') ?: [] as $index => $xf) {
      $id = (int) $xf['numFmtId'];
      if (isset($custom[$id])) {
        $code = strtolower($custom[$id]);
        // Remove quoted literals, escaped characters and bracket directives.
        $code = preg_replace('~"[^"]*"|\\\\.|\\[[^\\]]*\\]|_.|\\*.~', '', $code);
        if (preg_match('/[yd]/', $code)) {
          $styles[$index] = preg_match('/[hs]/', $code) ? 'datetime' : 'date';
        }
      }
      elseif ($id === 22) {
        $styles[$index] = 'datetime';
      }
      elseif (in_array($id, [14, 15, 16, 17, 27, 28, 29, 30, 31, 34, 35, 36, 50, 51, 52, 53, 54, 57, 58], TRUE)) {
        $styles[$index] = 'date';
      }
    }
    return $styles;
  }

  private static function excelDate(string $value, bool $date1904, string $type): string {
    if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 || (float) $value >= 2958466) {
      throw new \RuntimeException('Invalid Excel calendar date.');
    }
    $serial = (float) $value;
    $days = (int) floor($serial);
    if (!$date1904 && $days === 60) {
      throw new \RuntimeException('Excel serial 60 represents the nonexistent date 1900-02-29.');
    }
    $base = new \DateTimeImmutable($date1904 ? '1904-01-01' : ($days < 60 ? '1899-12-31' : '1899-12-30'), new \DateTimeZone('UTC'));
    $date = $base->modify('+' . $days . ' days');
    if ($type === 'datetime') {
      $date = $date->modify('+' . (int) round(($serial - $days) * 86400) . ' seconds');
    }
    if ((int) $date->format('Y') > 9999) {
      throw new \RuntimeException('Excel calendar date is out of range.');
    }
    return $date->format($type === 'datetime' ? 'Y-m-d\\TH:i:s' : 'Y-m-d');
  }

  private static function readCell(
    \SimpleXMLElement $cell,
    string $type,
    array $strings,
    string $reference
  ): string {

    $cell->registerXPathNamespace(
      'x',
      self::NS_MAIN
    );

    $values = $cell->xpath('./x:v');

    $value = isset($values[0])
      ? (string) $values[0]
      : '';

    $formulas = $cell->xpath('./x:f');

    if ($formulas && $value === '') {
      // Some XLSX writers identify a formula's empty string result with
      // t="str" but omit its empty <v> element. Keep that result blank.
      if ($type === 'str') {
        return '';
      }
      throw new \RuntimeException(
        'Formula in cell ' . $reference . ' has no saved result. Recalculate and save the workbook in Excel or LibreOffice, then upload it again.'
      );
    }

    switch ($type) {

      case 's':

        if (
          !ctype_digit($value) ||
          !array_key_exists((int) $value, $strings)
        ) {
          throw new \RuntimeException(
            'Invalid shared string reference.'
          );
        }

        return $strings[(int) $value];

      case 'inlineStr':

        $parts = $cell->xpath(
          './x:is/x:t | ./x:is/x:r/x:t'
        );

        $text = '';

        foreach ($parts ?: [] as $part) {
          $text .= (string) $part;
        }

        return $text;

      case 'b':

        if (!in_array($value, ['0', '1'], TRUE)) {
          throw new \RuntimeException(
            'Invalid Boolean cell value.'
          );
        }

        return $value === '1' ? 'true' : 'false';

      case 'e':

        throw new \RuntimeException(
          'Spreadsheet contains an Excel error cell.'
        );

      default:

        return $value;
    }
  }

  private static function columnIndex(
    string $reference
  ): int {

    if (
      !preg_match(
        '/^([A-Z]{1,3})[1-9][0-9]{0,6}$/D',
        $reference,
        $matches
      )
    ) {
      throw new \RuntimeException(
        'Invalid worksheet cell reference.'
      );
    }

    $index = 0;

    foreach (str_split($matches[1]) as $letter) {

      $index = $index * 26 + ord($letter) - 64;
    }

    if ($index < 1 || $index > self::MAX_COLUMNS) {
      throw new \RuntimeException(
        'Maximum 100 columns supported.'
      );
    }

    return $index - 1;
  }

  private static function append(
    array &$rows,
    array $row,
    int &$totalBytes
  ): void {

    $row = array_map(
      static fn($value) => (string) $value,
      $row
    );

    if (
      !array_filter(
        $row,
        static fn($value) => trim($value) !== ''
      )
    ) {
      return;
    }

    if (
      count($rows) >= self::MAX_ROWS ||
      count($row) > self::MAX_COLUMNS
    ) {
      throw new \RuntimeException(
        'Spreadsheet row or column limit exceeded.'
      );
    }

    foreach ($row as $value) {

      if (
        !mb_check_encoding($value, 'UTF-8') ||
        strlen($value) > self::MAX_CELL_SIZE
      ) {
        throw new \RuntimeException(
          'Cells must be UTF-8 and at most 32 KB.'
        );
      }

      $totalBytes += strlen($value);

      if ($totalBytes > self::MAX_DATA_SIZE) {
        throw new \RuntimeException(
          'Expanded cell data exceeds 2 MB.'
        );
      }
    }

    $rows[] = $row;
  }

}
