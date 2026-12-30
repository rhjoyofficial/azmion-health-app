<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Tasks\FinishTask;
use App\Modules\Support\Actions\Tasks\ListTasks;
use App\Modules\Support\Actions\Tasks\TakeTask;
use App\Modules\Support\Http\Requests\TaskOutcomeRequest;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The one work list of the office (AD-18, plan-WP-15 decision 23). */
final class SupportTaskController
{
    public function index(Request $request, #[CurrentUser] User $staff, ListTasks $tasks): Response
    {
        return AuthPages::render('admin/support/tasks', ['list' => $tasks->handle($staff, $request)->toArray(), 'tasksUrl' => '/admin/support/tasks']);
    }

    public function take(string $task, #[CurrentUser] User $staff, TakeTask $take): RedirectResponse
    {
        $take->handle($staff, strtolower($task));

        return self::back('task_taken');
    }

    public function outcome(TaskOutcomeRequest $request, string $task, #[CurrentUser] User $staff, FinishTask $finish): RedirectResponse
    {
        $finish->handle($staff, strtolower($task), $request->isReached(), $request->note());

        return self::back($request->isReached() ? 'task_done' : 'task_again');
    }

    public function number(string $task, #[CurrentUser] User $staff, ListTasks $tasks): JsonResponse
    {
        return new JsonResponse(['phone' => $tasks->number($staff, strtolower($task))]);
    }

    private static function back(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("support_office.toast.{$toast}")]);

        return redirect()->back(303, [], PublicUrl::to('/admin/support/tasks'));
    }
}
