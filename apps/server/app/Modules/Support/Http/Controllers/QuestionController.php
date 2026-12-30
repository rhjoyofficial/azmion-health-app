<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Complaints\OwnQuestions;
use App\Modules\Support\Http\Requests\AnswerQuestionRequest;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Our questions to the doctor of this login (plan-WP-15 decision 29). */
final class QuestionController
{
    private const string URL = '/console/questions';

    public function index(Request $request, #[CurrentUser] User $doctor, OwnQuestions $questions): Response
    {
        return AuthPages::render('console/questions/index', ['list' => $questions->list($doctor, $request)->toArray(), 'questionsUrl' => self::URL]);
    }

    public function show(string $statement, #[CurrentUser] User $doctor, OwnQuestions $questions): Response
    {
        $question = $questions->show($doctor, strtolower($statement));

        return AuthPages::render('console/questions/one', ['question' => $question, 'answerUrl' => self::URL."/{$question['id']}/answer", 'listUrl' => self::URL]);
    }

    public function answer(AnswerQuestionRequest $request, string $statement, #[CurrentUser] User $doctor, OwnQuestions $questions): RedirectResponse
    {
        $questions->answer($doctor, strtolower($statement), $request->answer());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('questions.toast.answered')]);

        return redirect()->to(PublicUrl::to(self::URL.'/'.strtolower($statement)), 303);
    }
}
