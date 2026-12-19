<?php

use App\Models\Level;
use Illuminate\Database\Migrations\Migration;

/**
 * The Order reviews admin area (user, 2026-12-19): levels that see
 * Enrollments see it; levels that manage levels and admins also work it.
 * The DMZ admin changes either on the Levels page. Levels are the Sun's;
 * a satellite takes the Sun's on its next push.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Level::all() as $level) {
            $tasks = (array) $level->tasks;
            if (in_array('sun.enrollments', $tasks, true)) {
                $tasks[] = 'sun.order_reviews';
            }
            if (in_array('sun.levels.change', $tasks, true)) {
                $tasks[] = 'sun.order_reviews';
                $tasks[] = 'sun.order_reviews.change';
            }
            $tasks = array_values(array_unique($tasks));
            if ($tasks !== (array) $level->tasks) {
                $level->tasks = $tasks;
                $level->save();
            }
        }
    }

    public function down(): void
    {
        foreach (Level::all() as $level) {
            $level->tasks = array_values(array_diff((array) $level->tasks, ['sun.order_reviews', 'sun.order_reviews.change']));
            $level->save();
        }
    }
};
