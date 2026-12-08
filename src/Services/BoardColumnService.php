<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Board;
use App\Models\Project;
use App\Models\User;
use App\Repositories\BoardRepository;
use App\Repositories\BoardStatusRepository;
use App\Repositories\BoardStatusTransitionRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskRepository;
use Psr\Log\LoggerInterface;

/**
 * Editing one board's columns after it was created: add, rename, recolour,
 * reorder, set a WIP limit, choose the "new cards land here" and "done"
 * columns, delete. (Status TEMPLATES only shape boards created later.)
 *
 * Who may do it is the same rule as renaming the board (BoardPolicy::
 * assertCanUpdate). Every method returns the board's full column list
 * afterwards, so the client can simply replace what it had.
 *
 * Invariants kept here:
 *   - a board always has at least one column, and exactly one default;
 *   - a column name (slug) is unique on its board;
 *   - completed_at matches the column a card is in - stamped in a final
 *     column, cleared elsewhere - whenever a flag changes or cards move.
 */
final class BoardColumnService extends AbstractService
{
    private const CATEGORIES = ['todo', 'in_progress', 'done'];

    /** What a column can require of a card entering it (board_statuses.required_fields). */
    public const REQUIRABLE_FIELDS = ['assignee', 'resolution', 'spent_time'];

    public function __construct(
        private readonly BoardRepository $boards,
        private readonly BoardStatusRepository $statuses,
        private readonly BoardStatusTransitionRepository $transitions,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly TaskRepository $tasks,
        private readonly BoardPolicy $policy,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $data Already validated by CreateBoardStatusRequestValidator.
     *
     * @return list<array<string, mixed>>
     */
    public function create(User $actor, int $boardId, array $data): array
    {
        $board = $this->authorize($actor, $boardId);
        $name  = trim((string) $data['name']);
        $slug  = $this->slugFor($board->id, $name);

        $isDefault = filter_var($data['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $this->tasks->atomically(function () use ($board, $data, $name, $slug, $isDefault): void {
            $this->boards->lockForUpdate($board->id);

            $id = $this->statuses->create($board->id, [
                'name'       => $name,
                'slug'       => $slug,
                'category'   => $this->category($data['category'] ?? 'todo'),
                'color'      => (string) ($data['color'] ?? '#94A3B8'),
                'position'   => $this->statuses->nextPosition($board->id),
                'wip_limit'  => $this->wipLimit($data['wip_limit'] ?? null),
                'required_fields' => $this->requiredFields($data['required_fields'] ?? []),
                'is_default' => $isDefault ? 1 : 0,
                'is_final'   => filter_var($data['is_final'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            ]);

            if ($isDefault) {
                $this->statuses->clearDefaultExcept($board->id, $id);
            }
        });

        $this->logger->info('Board column created', ['actor_id' => $actor->id, 'board_id' => $board->id, 'name' => $name]);

        return $this->statuses->forBoard($board->id);
    }

    /**
     * @param array<string, mixed> $data Already validated by UpdateBoardStatusRequestValidator.
     *
     * @return list<array<string, mixed>>
     */
    public function update(User $actor, int $boardId, int $statusId, array $data): array
    {
        $board  = $this->authorize($actor, $boardId);
        $status = $this->requireStatus($board->id, $statusId);

        $attributes = [];

        if (array_key_exists('name', $data) && trim((string) $data['name']) !== '') {
            $name = trim((string) $data['name']);
            $attributes['name'] = $name;
            $attributes['slug'] = $this->slugFor($board->id, $name, $statusId);
        }

        if (array_key_exists('category', $data) && $data['category'] !== null) {
            $attributes['category'] = $this->category($data['category']);
        }

        if (array_key_exists('color', $data) && $data['color'] !== null) {
            $attributes['color'] = (string) $data['color'];
        }

        if (array_key_exists('wip_limit', $data)) {
            $attributes['wip_limit'] = $this->wipLimit($data['wip_limit']);
        }

        if (array_key_exists('required_fields', $data)) {
            $attributes['required_fields'] = $this->requiredFields($data['required_fields'] ?? []);
        }

        $wasFinal = (bool) $status['is_final'];
        $isFinal  = array_key_exists('is_final', $data) && $data['is_final'] !== null
            ? filter_var($data['is_final'], FILTER_VALIDATE_BOOLEAN)
            : $wasFinal;
        $attributes['is_final'] = $isFinal ? 1 : 0;

        $makeDefault = false;

        if (array_key_exists('is_default', $data) && $data['is_default'] !== null) {
            $wantsDefault = filter_var($data['is_default'], FILTER_VALIDATE_BOOLEAN);

            if (!$wantsDefault && (bool) $status['is_default']) {
                throw new ValidationException(
                    [['field' => 'is_default', 'message' => 'New cards have to land somewhere: make another column the default instead.']],
                    'The given data was invalid.',
                );
            }

            $makeDefault = $wantsDefault && !(bool) $status['is_default'];
        }

        $this->tasks->atomically(function () use ($board, $statusId, $attributes, $makeDefault, $wasFinal, $isFinal): void {
            $this->boards->lockForUpdate($board->id);
            $this->statuses->update($statusId, $attributes);

            if ($makeDefault) {
                $this->statuses->update($statusId, ['is_default' => 1]);
                $this->statuses->clearDefaultExcept($board->id, $statusId);
            }

            // Turning "done" on or off for a column changes what its cards are.
            if ($wasFinal !== $isFinal) {
                $this->tasks->syncCompletionForStatus($statusId, $isFinal);
            }
        });

        $this->logger->info('Board column updated', [
            'actor_id'  => $actor->id,
            'board_id'  => $board->id,
            'status_id' => $statusId,
            'fields'    => array_keys($attributes),
        ]);

        return $this->statuses->forBoard($board->id);
    }

    /**
     * @param list<int> $orderedIds Every column of the board, in the new left-to-right order.
     *
     * @return list<array<string, mixed>>
     */
    public function reorder(User $actor, int $boardId, array $orderedIds): array
    {
        $board   = $this->authorize($actor, $boardId);
        $ordered = array_values(array_map('intval', $orderedIds));
        $current = array_map(static fn (array $s): int => $s['id'], $this->statuses->forBoard($board->id));

        $sortedNew = $ordered;
        $sortedOld = $current;
        sort($sortedNew);
        sort($sortedOld);

        // Exactly this board's columns, each once - anything else is a client
        // working from a stale list, and guessing would scramble the board.
        if ($sortedNew !== $sortedOld) {
            throw new ValidationException(
                [['field' => 'status_ids', 'message' => 'The column list is out of date. Reload the board and try again.']],
                'The given data was invalid.',
            );
        }

        $this->tasks->atomically(function () use ($board, $ordered): void {
            $this->boards->lockForUpdate($board->id);
            $this->statuses->reorder($board->id, $ordered);
        });

        return $this->statuses->forBoard($board->id);
    }

    /**
     * Delete a column. Its cards - including completed ones the board no
     * longer shows - go to $moveTo, which is required when there are any.
     *
     * @return list<array<string, mixed>>
     */
    public function delete(User $actor, int $boardId, int $statusId, ?int $moveTo): array
    {
        $board  = $this->authorize($actor, $boardId);
        $status = $this->requireStatus($board->id, $statusId);

        if (count($this->statuses->forBoard($board->id)) <= 1) {
            throw new ValidationException(
                [['field' => 'id', 'message' => 'A board needs at least one column.']],
                'The given data was invalid.',
            );
        }

        $cardCount = $this->tasks->countInStatus($statusId);
        $target    = null;

        if ($moveTo !== null) {
            if ($moveTo === $statusId) {
                throw new ValidationException(
                    [['field' => 'move_to', 'message' => 'Choose a different column to move the cards to.']],
                    'The given data was invalid.',
                );
            }

            $target = $this->statuses->find($board->id, $moveTo);

            if ($target === null) {
                throw new ValidationException(
                    [['field' => 'move_to', 'message' => 'That column is not on this board.']],
                    'The given data was invalid.',
                );
            }
        } elseif ($cardCount > 0) {
            throw new ValidationException(
                [['field' => 'move_to', 'message' => sprintf(
                    'This column has %d %s. Choose a column to move %s to.',
                    $cardCount,
                    $cardCount === 1 ? 'card' : 'cards',
                    $cardCount === 1 ? 'it' : 'them',
                )]],
                'The given data was invalid.',
            );
        }

        $moved = $this->tasks->atomically(function () use ($board, $status, $statusId, $target): int {
            $this->boards->lockForUpdate($board->id);

            $moved = 0;

            if ($target !== null) {
                // The cards go to the END of the target column, in their order.
                $targetId = (int) $target['id'];
                $ids      = array_merge($this->tasks->idsInStatus($targetId), $this->tasks->idsInStatus($statusId));
                $moved    = $this->tasks->countInStatus($statusId);

                $this->tasks->reorder($targetId, $ids);
                $this->tasks->syncCompletionForStatus($targetId, (bool) $target['is_final']);

                // Moves that led into the deleted column now lead to its heir.
                $this->transitions->retarget($statusId, $targetId);
            }

            $this->transitions->deleteForStatus($statusId);
            $this->statuses->softDelete($statusId);

            // Never leave the board without a column for new cards.
            if ((bool) $status['is_default']) {
                $heir = $target !== null ? (int) $target['id'] : $this->statuses->forBoard($board->id)[0]['id'];
                $this->statuses->update($heir, ['is_default' => 1]);
            }

            $remaining = array_map(static fn (array $s): int => $s['id'], $this->statuses->forBoard($board->id));
            $this->statuses->reorder($board->id, $remaining);

            return $moved;
        });

        $this->logger->info('Board column deleted', [
            'actor_id'    => $actor->id,
            'board_id'    => $board->id,
            'status_id'   => $statusId,
            'cards_moved' => $moved,
        ]);

        return $this->statuses->forBoard($board->id);
    }

    // ------------------------------------------------------------ workflow

    /**
     * The board's workflow: for each listed column, the only columns its
     * cards may move to. A column left out, or listed with no targets, is
     * unrestricted.
     *
     * @param list<array{from_status_id?: mixed, to_status_ids?: mixed}> $rules
     *
     * @return list<array{from_status_id: int, to_status_ids: list<int>}>
     */
    public function setTransitions(User $actor, int $boardId, array $rules): array
    {
        $board = $this->authorize($actor, $boardId);
        $known = array_map(static fn (array $s): int => $s['id'], $this->statuses->forBoard($board->id));

        $targetsByFrom = [];

        foreach ($rules as $rule) {
            $from    = (int) ($rule['from_status_id'] ?? 0);
            $targets = array_map('intval', is_array($rule['to_status_ids'] ?? null) ? $rule['to_status_ids'] : []);

            foreach ([$from, ...$targets] as $id) {
                if (!in_array($id, $known, true)) {
                    throw new ValidationException(
                        [['field' => 'transitions', 'message' => 'The column list is out of date. Reload the board and try again.']],
                        'The given data was invalid.',
                    );
                }
            }

            // Staying put (reordering) is always allowed; it is not a rule.
            $targets = array_values(array_unique(array_filter($targets, static fn (int $to): bool => $to !== $from)));

            if ($targets !== []) {
                $targetsByFrom[$from] = $targets;
            }
        }

        $this->tasks->atomically(function () use ($board, $targetsByFrom): void {
            $this->boards->lockForUpdate($board->id);
            $this->transitions->replaceForBoard($board->id, $targetsByFrom);
        });

        $this->logger->info('Board workflow updated', [
            'actor_id'           => $actor->id,
            'board_id'           => $board->id,
            'restricted_columns' => count($targetsByFrom),
        ]);

        return $this->transitions->forBoard($board->id);
    }

    // ------------------------------------------------------------- helpers

    /**
     * @return string The SET value, e.g. "assignee,resolution".
     */
    private function requiredFields(mixed $value): string
    {
        $fields = is_array($value) ? array_values(array_unique(array_map('strval', $value))) : [];

        foreach ($fields as $field) {
            if (!in_array($field, self::REQUIRABLE_FIELDS, true)) {
                throw new ValidationException(
                    [['field' => 'required_fields', 'message' => 'A column can require: assignee, resolution, spent_time.']],
                    'The given data was invalid.',
                );
            }
        }

        return implode(',', $fields);
    }

    private function authorize(User $actor, int $boardId): Board
    {
        $board = $this->boards->findById($boardId);

        if ($board === null) {
            throw new NotFoundException('That board could not be found.');
        }

        $project = $this->projects->findById($board->projectId);

        if (!$project instanceof Project) {
            throw new NotFoundException('That project could not be found.');
        }

        $this->policy->assertCanUpdate($actor, $project, $this->projectMembers->roleSlugFor($project->id, $actor->id));

        return $board;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireStatus(int $boardId, int $statusId): array
    {
        $status = $this->statuses->find($boardId, $statusId);

        if ($status === null) {
            throw new NotFoundException('That column could not be found on this board.');
        }

        return $status;
    }

    private function slugFor(int $boardId, string $name, ?int $exceptId = null): string
    {
        $slug = strtolower($name);
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug, '-') ?: 'column';

        if ($this->statuses->slugTaken($boardId, $slug, $exceptId)) {
            throw new ValidationException(
                [['field' => 'name', 'message' => 'This board already has a column with that name.']],
                'The given data was invalid.',
            );
        }

        return $slug;
    }

    private function category(mixed $value): string
    {
        $value = (string) $value;

        if (!in_array($value, self::CATEGORIES, true)) {
            throw new ValidationException(
                [['field' => 'category', 'message' => 'Category must be one of: todo, in_progress, done.']],
                'The given data was invalid.',
            );
        }

        return $value;
    }

    /** 0 or empty means "no limit". */
    private function wipLimit(mixed $value): ?int
    {
        return $value === null || $value === '' || (int) $value <= 0 ? null : (int) $value;
    }
}
