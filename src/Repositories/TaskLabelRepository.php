<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Resolves the tasks <-> labels junction (see task_labels migration).
 *
 * `sync()` always replaces the whole set for a task rather than diffing,
 * matching how few labels a single card carries in practice - simpler and
 * no less correct than computing an add/remove delta.
 */
final class TaskLabelRepository extends AbstractRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function forTask(int $taskId): array
    {
        return $this->fetchAll(
            'SELECT l.id, l.name, l.slug, l.color
             FROM task_labels tl
             INNER JOIN labels l ON l.id = tl.label_id
             WHERE tl.task_id = :task AND l.deleted_at IS NULL
             ORDER BY l.name ASC',
            ['task' => $taskId],
        );
    }

    /**
     * Batch form of forTask(), keyed by task_id - the list and board views
     * show every card's labels in one query instead of one per card.
     *
     * @param list<int> $taskIds
     *
     * @return array<int, list<array<string, mixed>>>
     */
    public function forTasks(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($taskIds), '?'));

        $rows = $this->run(
            "SELECT tl.task_id, l.id, l.name, l.slug, l.color
             FROM task_labels tl
             INNER JOIN labels l ON l.id = tl.label_id
             WHERE tl.task_id IN ($placeholders) AND l.deleted_at IS NULL
             ORDER BY l.name ASC",
            array_values($taskIds),
        )->fetchAll();

        $byTask = [];

        foreach ($rows as $row) {
            $taskId = (int) $row['task_id'];
            $byTask[$taskId][] = ['id' => (int) $row['id'], 'name' => $row['name'], 'slug' => $row['slug'], 'color' => $row['color']];
        }

        return $byTask;
    }

    /**
     * Replace every label on a task with exactly $labelIds.
     *
     * @param list<int> $labelIds
     */
    public function sync(int $taskId, array $labelIds, ?int $assignedBy): void
    {
        $labelIds = array_values(array_unique($labelIds));

        $this->transaction(function () use ($taskId, $labelIds, $assignedBy): void {
            $this->execute('DELETE FROM task_labels WHERE task_id = :task', ['task' => $taskId]);

            if ($labelIds === []) {
                return;
            }

            // One multi-row INSERT instead of one round-trip per label.
            $rows      = [];
            $bindings  = [];

            foreach ($labelIds as $i => $labelId) {
                $rows[] = "(:task_id_{$i}, :label_id_{$i}, :assigned_by_{$i})";

                $bindings["task_id_{$i}"]     = $taskId;
                $bindings["label_id_{$i}"]    = $labelId;
                $bindings["assigned_by_{$i}"] = $assignedBy;
            }

            $this->run(
                'INSERT INTO task_labels (task_id, label_id, assigned_by) VALUES ' . implode(', ', $rows),
                $bindings,
            );
        });
    }
}
