<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Modules\Prescriptions\Actions\Medicines\AnswerAboutContent;
use App\Modules\Prescriptions\Actions\Medicines\AskAboutContent;
use App\Modules\Prescriptions\Actions\Medicines\ForbidContent;
use App\Modules\Prescriptions\Http\Requests\AnswerAboutContentRequest;
use App\Modules\Prescriptions\Http\Requests\AskAboutContentRequest;
use App\Modules\Prescriptions\Http\Requests\ForbidContentRequest;
use App\Modules\Prescriptions\Http\Support\ContentsPage;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The contents of medicines (plan-WP-17 decision 10): to forbid one takes one person and works at once; everything that makes the list
 * weaker is a question that another person answers.
 */
final class ContentsController
{
    public const string PAGE = '/admin/contents';

    public function index(Request $request, ContentsPage $page): Response
    {
        return Inertia::render('admin/contents/index', $page->props(SignedInUser::of($request), ListQuery::from($request), $request->query('open')));
    }

    public function forbid(ForbidContentRequest $request, string $ingredient, ForbidContent $forbid): RedirectResponse
    {
        $forbid->handle(SignedInUser::of($request), strtolower($ingredient), trim($request->string('source')->toString()), trim($request->string('reason')->toString()));

        return self::saved('rx_contents.toast.forbidden');
    }

    public function ask(AskAboutContentRequest $request, AskAboutContent $ask): RedirectResponse
    {
        $ask->handle(SignedInUser::of($request), $request->string('kind')->toString(), $request->text('name'), $request->text('ingredientId'), $request->text('group'),
            (string) $request->text('reason'), (string) $request->text('source'));

        return self::saved('rx_contents.toast.asked');
    }

    public function answer(AnswerAboutContentRequest $request, string $question, AnswerAboutContent $answer): RedirectResponse
    {
        $answer->handle(SignedInUser::of($request), strtolower($question), $request->input('answer') === 'yes', trim($request->string('reason')->toString()));

        return self::saved('rx_contents.toast.answered');
    }

    private static function saved(string $words): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($words)]);

        return new RedirectResponse(PublicUrl::to(self::PAGE), 303);
    }
}
