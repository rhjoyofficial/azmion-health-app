<?php

declare(strict_types=1);

namespace App\Core\Sheets;

/**
 * A cell of a table that we give out (plan-WP-13 decision 43): one that begins like a formula gets a quote mark in front, so that no program
 * works it out. A plain number below zero stays a number.
 */
final class SafeCell
{
    public static function of(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 && preg_match('/^-\d+(\.\d+)?$/', $text) !== 1 ? "'{$text}" : $text;
    }
}
