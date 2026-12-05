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
      case 'decimal': if (preg_match('/^-?(0|[1-9][0-9]{0,13})(\.[0-9]{1,6})?$/D', $s)) { return $s; } break;
      case 'boolean': if (in_array(strtolower($s), ['true','false','yes','no'], TRUE)) { return in_array(strtolower($s), ['true','yes'], TRUE) ? 1 : 0; } break;
      case 'email': if (filter_var($s, FILTER_VALIDATE_EMAIL) && strlen($s) <= 254) { return $s; } break;
      case 'date': case 'datetime':
        $s = str_replace('T', ' ', $s); $format = $type === 'date' ? 'Y-m-d' : (strlen($s) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s');
        $d = \DateTimeImmutable::createFromFormat('!' . $format, $s, new \DateTimeZone('UTC'));
        if ($d && $d->format($format) === $s) { return $d->format($type === 'date' ? 'Y-m-d' : 'Y-m-d\TH:i:s'); } break;
    }
    throw new \InvalidArgumentException('Value is incompatible with ' . $type . '.');
  }
}
