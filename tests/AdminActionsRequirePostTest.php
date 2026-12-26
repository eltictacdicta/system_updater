<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

require_once dirname(__DIR__) . '/controller/admin_updater.php';
require_once dirname(__DIR__) . '/controller/admin_plugin_store.php';

/**
 * requireCsrf() devuelve TRUE en GET, así que processActions() debe cortar las
 * acciones que cambian estado antes de despacharlas.
 */
final class AdminActionsRequirePostTest extends TestCase
{
    #[Test]
    #[DataProvider('mutatingActions')]
    public function aGetRequestIsRejectedBeforeDispatch(string $class, string $query): void
    {
        $reflection = new ReflectionClass($class);
        $controller = $reflection->newInstanceWithoutConstructor();
        (new ReflectionProperty(\fs_controller::class, 'request'))->setValue($controller, Request::create('/index.php?' . $query));
        (new ReflectionProperty(\fs_controller::class, 'core_log'))->setValue($controller, new \fs_core_log($class));

        // Sin gestores inicializados: llegar a despachar la acción lanzaría un Error.
        $reflection->getMethod('processActions')->invoke($controller);

        $this->assertSame('Esta acción solo acepta peticiones POST.', $controller->errorMessage);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mutatingActions(): array
    {
        return [
            'borrar backups' => ['admin_updater', 'action=delete_backup_group&base_name=x'],
            'restaurar' => ['admin_updater', 'action=restore_complete&file=x'],
            'actualizar plugin' => ['admin_updater', 'action=update_plugin&plugin=x'],
            'quitar mantenimiento' => ['admin_updater', 'action=disable_maintenance'],
            'activar plugin' => ['admin_plugin_store', 'action=activate&plugin_name=x'],
            'borrar config privada' => ['admin_plugin_store', 'action=delete_private_config'],
        ];
    }
}
