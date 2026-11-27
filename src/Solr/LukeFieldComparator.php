<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Solr;

/**
 * Finds fields whose segments disagree with the schema on index options.
 *
 * Lucene 9+ refuses to mix, within one field name, documents indexed with
 * different index options, term vector or norms settings. After a schema
 * change, every write that touches such a field fails with "cannot change
 * field ... to inconsistent index options", and clearing the index does not
 * help while older segments survive.
 *
 * Solr's Luke handler reports two flag strings per field: "schema" (what the
 * current schema asks for) and "index" (read from a live document's field
 * info, i.e. what the segments hold). Comparing only the flags Lucene keeps
 * consistent avoids false alarms from flags Luke derives differently on the
 * two sides (tokenized, doc values, multi-valued).
 */
final class LukeFieldComparator {

  /**
   * Luke flags Lucene requires to be the same for every document of a field.
   *
   * F, P and H together encode the index options (docs only, docs and
   * frequencies, positions, offsets); V is "term vectors stored" and O is
   * "omit norms". Each was shown to make writes fail when changed on a live
   * Solr 9 collection.
   */
  public const CONSISTENT_FLAGS = [
    'F' => 'Omit Term Frequencies & Positions',
    'P' => 'Omit Positions',
    'H' => 'Store Offsets with Positions',
    'V' => 'TermVector Stored',
    'O' => 'Omit Norms',
  ];

  /**
   * Returns the fields whose schema and segment flags conflict.
   *
   * @param array<string, mixed> $fields
   *   The "fields" element of a Luke response (numTerms=0).
   *
   * @return list<array{field: string, type: string, schema: string, index: string, flags: array<string, string>}>
   *   One entry per conflicting field. "flags" maps each differing flag
   *   letter to "schema" or "index", naming the side that has it.
   */
  public static function conflicts(array $fields): array {
    $conflicts = [];
    foreach ($fields as $name => $info) {
      if (!is_array($info) || !is_string($info['schema'] ?? NULL) || !is_string($info['index'] ?? NULL)) {
        continue;
      }
      $schema = $info['schema'];
      $index = $info['index'];
      // Luke prints a placeholder instead of flags for unstored fields, and
      // nothing at all for fields without terms; neither can be compared.
      if (!self::isFlagString($index) || !self::isFlagString($schema)) {
        continue;
      }
      // A field the schema no longer indexes cannot receive new postings, so
      // there is nothing for Lucene to reject.
      if (!str_contains($schema, 'I') || !str_contains($index, 'I')) {
        continue;
      }
      $differences = [];
      foreach (array_keys(self::CONSISTENT_FLAGS) as $flag) {
        $in_schema = str_contains($schema, $flag);
        $in_index = str_contains($index, $flag);
        if ($in_schema !== $in_index) {
          $differences[$flag] = $in_schema ? 'schema' : 'index';
        }
      }
      if ($differences) {
        $conflicts[] = [
          'field' => (string) $name,
          'type' => is_string($info['type'] ?? NULL) ? $info['type'] : '',
          'schema' => $schema,
          'index' => $index,
          'flags' => $differences,
        ];
      }
    }
    return $conflicts;
  }

  /**
   * Whether a value looks like a Luke flag string ("ITS-UMV------H----").
   */
  public static function isFlagString(string $value): bool {
    return (bool) preg_match('/^[A-Za-z-]{10,}$/', $value);
  }

}
