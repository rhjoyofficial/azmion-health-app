<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Refunds: by hand, the second person, again, into the wallet, done in the panel of the bank. Not built yet: every address answers 404 until group C of WP-13a fills it. */
final class RefundsController
{
    public function index(): never
    {
        throw new NotFoundHttpException;
    }

    public function store(): never
    {
        throw new NotFoundHttpException;
    }

    public function approve(): never
    {
        throw new NotFoundHttpException;
    }

    public function refuse(): never
    {
        throw new NotFoundHttpException;
    }

    public function again(): never
    {
        throw new NotFoundHttpException;
    }

    public function toWallet(): never
    {
        throw new NotFoundHttpException;
    }

    public function panel(): never
    {
        throw new NotFoundHttpException;
    }
}
