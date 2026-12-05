<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Support;

use App\Application\Linking\Contracts\LinkableRecordSourceInterface;
use App\Application\Linking\DTOs\LinkableRecordDTO;

/**
 * The example things as linkable records, for tests: the same type as ExampleThingSource, so a
 * survey of one can be copied to another found by search. Every viewer sees every record in
 * $records (reset() puts back thing-1 and thing-3); search() matches the title, without case.
 */
final class ExampleThingLinkableSource implements LinkableRecordSourceInterface
{
    /** @var list<LinkableRecordDTO> */
    public static array $records = [];

    public static function reset(): void
    {
        self::$records = [
            new LinkableRecordDTO(ExampleThingSource::TYPE, 'thing-1', 'Partida de ejemplo'),
            new LinkableRecordDTO(ExampleThingSource::TYPE, 'thing-3', 'Otra partida de ejemplo'),
        ];
    }

    public function type(): string
    {
        return ExampleThingSource::TYPE;
    }

    public function label(): string
    {
        return 'Cosa de ejemplo';
    }

    public function search(string $query, string $viewerId, int $limit): array
    {
        $matching = array_filter(
            self::$records,
            static fn (LinkableRecordDTO $record): bool => $query === '' || mb_stripos($record->title, $query) !== false,
        );

        return array_slice(array_values($matching), 0, $limit);
    }

    public function find(string $id, string $viewerId): ?LinkableRecordDTO
    {
        foreach (self::$records as $record) {
            if ($record->id === $id) {
                return $record;
            }
        }

        return null;
    }
}
