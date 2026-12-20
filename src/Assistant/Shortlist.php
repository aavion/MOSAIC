<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Access\Decision;
use App\Catalog\Catalog;
use App\Catalog\Entry;
use App\Gateway\Deadline;

/** Rank locally before projecting schemas. Keep at most the configured number of candidates in memory. */
final class Shortlist
{
    private readonly array $identifiers;
    private readonly array $lowercase;
    private readonly array $terms;
    private readonly \SplPriorityQueue $best;
    private int $seen = 0;

    /** Bound scoring work even for questions containing thousands of distinct words. */
    public function __construct(#[\SensitiveParameter] string $question, private readonly int $limit)
    {
        $lower = mb_strtolower($question);
        preg_match_all('/[a-z0-9][a-z0-9_.-]*/i', $question, $matches);
        $names = array_map(static fn (string $word): string => rtrim($word, '.'), $matches[0]);
        $this->identifiers = array_fill_keys($names, true);
        $this->lowercase = array_change_key_case($this->identifiers);
        $terms = preg_split('/[^\p{L}\p{N}]+/u', $lower, flags: PREG_SPLIT_NO_EMPTY);
        $this->terms = array_slice(array_unique($terms), 0, 32);
        $this->best = new \SplPriorityQueue();
    }

    /** @return list<array> Visible contracts and operator-approved denial notices, best matches first. */
    public function search(Catalog $catalog, Deadline $deadline): array
    {
        foreach ($catalog->entries(deadline: $deadline) as $entry) {
            $tool = $entry->operation;
            $this->consider($tool->name, $tool->description, $entry);
        }
        foreach ($catalog->assistant->denied() as $name => $summary) {
            $this->consider($name, $summary, [
                'name' => $name, 'access' => Decision::Deny->value, 'description' => $summary,
                'reason' => 'You do not have permission to use this tool.',
            ]);
        }
        $results = [];
        foreach ($this->best as $candidate) {
            $results[] = $candidate instanceof Entry ? self::contract($candidate) : $candidate;
        }

        return array_reverse($results);
    }

    /** Report an incomplete search even when the most relevant matches fit the prompt. */
    public function limited(): bool
    {
        return $this->seen > $this->limit;
    }

    /** Prefer explicit identifiers, then words in names and descriptions. Evict later ties first. */
    private function consider(string $name, string $description, Entry|array $candidate): void
    {
        $lower = strtolower($name);
        $description = mb_strtolower(mb_strcut($description, 0, 4096));
        $score = isset($this->identifiers[$name]) ? 2000 : (isset($this->lowercase[$lower]) ? 1000 : 0);
        $words = preg_split('/[_.-]/', $lower);
        foreach ($this->terms as $term) {
            $score += in_array($term, $words, true) ? 8 : (str_contains($lower, $term) ? 3 : 0);
            $score += (int) str_contains($description, $term);
        }
        $this->best->insert($candidate, [-$score, ++$this->seen]);
        if ($this->best->count() > $this->limit) {
            $this->best->extract();
        }
    }

    /** Copy only public fields. A workflow's steps, execution mapping and connection are private. */
    private static function contract(Entry $entry): array
    {
        $tool = $entry->operation;
        $data = [
            'name' => $tool->name, 'access' => $entry->access->value, 'description' => $tool->description,
            'inputSchema' => self::schema($tool->schema),
        ];
        if (Decision::Hold === $entry->access) {
            $data['reason'] = 'Awaiting approval.';
        }

        return $data;
    }

    /** InputContract validates the public schema vocabulary. Omit example values in defaults at every depth. */
    private static function schema(array $schema): array
    {
        unset($schema['default']);
        if (isset($schema['properties'])) {
            $fields = [];
            foreach ($schema['properties'] as $name => $field) {
                $fields[$name] = self::schema((array) $field);
            }
            $schema['properties'] = (object) $fields;
        }
        if (isset($schema['items'])) {
            $schema['items'] = self::schema((array) $schema['items']);
        }

        return $schema;
    }
}
