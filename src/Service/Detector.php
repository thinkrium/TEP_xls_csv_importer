<?php
namespace Drupal\thinkrium_importer\Service;
final class Detector {
  public const TYPES = ['string'=>'Plain text','string_long'=>'Long text','integer'=>'Integer','decimal'=>'Decimal','boolean'=>'Boolean','email'=>'Email','date'=>'Date (ISO)','datetime'=>'Date and time (ISO)'];
  public static function detect(array $values, string $label): string {
    $values = array_values(array_filter($values, static fn($v) => trim($v) !== ''));
    if (!$values) { return 'string'; }
    foreach ($values as $v) { if (mb_strlen($v) > 255 || str_contains($v, "\n")) { return 'string_long'; } }
    if (preg_match('/\b(id|sku|zip|postal|phone|code|part number)\b/i', str_replace('_', ' ', $label))) { return 'string'; }
    foreach (['boolean','integer','decimal','date','datetime','email'] as $type) {
      try { foreach ($values as $v) { self::convert($v, $type); } return $type; } catch (\InvalidArgumentException) {}
    }
    return 'string';
  }
  public static function convert(string $v, string $type): mixed {
    $s = trim($v); if ($s === '') { return NULL; }
    switch ($type) {
      case 'string': if (mb_strlen($v) <= 255) { return $v; } break;
      case 'string_long': return $v;
      case 'integer': if (preg_match('/^-?(0|[1-9][0-9]*)$/D', $s) && filter_var($s, FILTER_VALIDATE_INT, ['options'=>['min_range'=>-2147483648,'max_range'=>2147483647]]) !== FALSE) { return (int) $s; } break;
      case 'decimal':
        $decimal = self::normalizeDecimal($s);
        if ($decimal !== NULL) { return $decimal; }
        break;
      case 'boolean': if (in_array(strtolower($s), ['true','false','yes','no'], TRUE)) { return in_array(strtolower($s), ['true','yes'], TRUE) ? 1 : 0; } break;
      case 'email': if (filter_var($s, FILTER_VALIDATE_EMAIL) && strlen($s) <= 254) { return $s; } break;
      case 'date': case 'datetime':
        $s = str_replace('T', ' ', $s); $format = $type === 'date' ? 'Y-m-d' : (strlen($s) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s');
        $d = \DateTimeImmutable::createFromFormat('!' . $format, $s, new \DateTimeZone('UTC'));
        if ($d && $d->format($format) === $s) { return $d->format($type === 'date' ? 'Y-m-d' : 'Y-m-d\TH:i:s'); } break;
    }
    throw new \InvalidArgumentException('Value is incompatible with ' . $type . '.');
  }

  /**
   * Fits an exported number to Drupal's decimal(20,6) storage.
   *
   * Keeps calculation results numeric without a floating-point conversion.
   */
  private static function normalizeDecimal(string $value): ?string {
    if (!preg_match('/^(-?)(0|[1-9][0-9]{0,63})(?:\.([0-9]{1,64}))?(?:[eE]([+-]?[0-9]{1,3}))?$/D', $value, $parts)) {
      return NULL;
    }
    $digits = $parts[2] . ($parts[3] ?? '');
    $significant = ltrim($digits, '0');
    if ($significant === '') {
      return '0';
    }
    $point = strlen($parts[2]) + (int) ($parts[4] ?? 0) - (strlen($digits) - strlen($significant));
    if ($point > 14) {
      return NULL;
    }
    if ($point < -6) {
      return '0';
    }
    if ($point <= 0) {
      $significant = str_repeat('0', 1 - $point) . $significant;
      $point = 1;
    }
    $padded = str_pad($significant, $point + 7, '0');
    $scaled = substr($padded, 0, $point + 6);
    if (ord($padded[$point + 6]) >= ord('5')) {
      // At most 20 digits are kept, which can exceed PHP's integer range.
      for ($i = strlen($scaled) - 1; $i >= 0 && $scaled[$i] === '9'; $i--) {
        $scaled[$i] = '0';
      }
      if ($i < 0) {
        $scaled = '1' . $scaled;
      }
      else {
        $scaled[$i] = chr(ord($scaled[$i]) + 1);
      }
    }
    $whole = ltrim(substr($scaled, 0, -6), '0');
    $fraction = rtrim(substr($scaled, -6), '0');
    if (strlen($whole) > 14) {
      return NULL;
    }
    $negative = $parts[1] === '-' && ($whole !== '' || $fraction !== '');
    return ($negative ? '-' : '') . ($whole === '' ? '0' : $whole)
      . ($fraction === '' ? '' : '.' . $fraction);
  }
}
