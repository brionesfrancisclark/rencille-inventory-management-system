<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Renders plain-PHP templates from app/Views inside a layout. Templates print values only through e().
 */
final class View
{
    /** Renders $view with $data, then the layout with the result as $content (no layout when null). */
    public static function render(string $view, array $data = [], ?string $layout = 'layout'): void
    {
        $content = self::capture($view, $data);
        echo $layout === null ? $content : self::capture($layout, ['content' => $content] + $data);
    }

    /**
     * A page of the logged-in area: the view inside the main layout, with what the layout needs
     * (account, sidebar entry and alert badge, one-time messages, theme). The sidebar shows only the pages the account may
     * open, and the alert badge only with View Stock Alerts.
     */
    public static function page(string $view, array $data, string $active): void
    {
        $user = Auth::user();
        $db = Database::app();
        $alerts = $user !== null && Auth::can('alerts.view')
            ? (new \App\Services\DashboardService($db, new \App\Services\SettingsService($db)))->alertCount() : 0;
        self::render($view, $data + [
            'user' => $user, 'active' => $active, 'alertCount' => $alerts,
            'flash' => Flash::take(), 'theme' => Web::theme($user),
        ]);
    }

    /** A "not found" page (404) inside the main layout, with a link back, then stop. */
    public static function notFound(string $title, string $text, string $backLabel, string $backHref, string $active): never
    {
        http_response_code(404);
        self::page('not-found', ['title' => $title, 'text' => $text, 'backLabel' => $backLabel, 'backHref' => $backHref], $active);
        exit;
    }

    /** A partial template as a string (sidebar, top bar, ...). */
    public static function partial(string $view, array $data = []): string
    {
        return self::capture('partials/' . $view, $data);
    }

    private static function capture(string $__view, array $__data): string
    {
        $__file = APP_ROOT . '/app/Views/' . $__view . '.php';
        if (!preg_match('#^[a-z0-9/_-]+$#', $__view) || !is_file($__file)) {
            throw new \RuntimeException("Unknown view '$__view'.");
        }
        extract($__data, EXTR_SKIP);
        ob_start();
        try {
            require $__file;
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }
}
