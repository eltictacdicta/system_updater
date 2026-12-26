<?php
/**
 * Actualizador del Sistema - Plugin system_updater
 * 
 * Extiende fs_controller para compatibilidad total con el framework.
 * Usa el sistema de templates del tema actual.
 * 
 * Maneja:
 * - Verificación de actualizaciones del núcleo y plugins
 * - Creación, restauración y eliminación de copias de seguridad
 * - Descarga de copias de seguridad
 * - Subida de copias de seguridad por chunks (Resumable.js)
 * - Actualización del núcleo y plugins
 * 
 * @author Javier Trujillo
 * @license LGPL-3.0-or-later
 * @version 1.0.0
 */

use FSFramework\Core\Plugin\PluginSchemaResyncer;
use FSFramework\Core\Plugin\PluginIntegrityReviewer;
use FSFramework\Core\Plugin\PluginUpdateOrderer;

require_once 'base/fs_controller.php';
require_once __DIR__ . '/../lib/maintenance_mode_compat.php';

/**
 * Página solo-administrador: descarga y despliega código desde un repositorio,
 * y reemplaza archivos de plugins. El acceso no puede depender de una fila de
 * rol.
 */
#[\FSFramework\Attribute\AdminOnly]
class admin_updater extends fs_controller
{
    /**
     * @var string URL del repositorio del núcleo
     */
    private const CORE_REPOSITORY_URL = 'https://github.com/eltictacdicta/fs-framework.git';

    /**
     * @var array Ramas candidatas del núcleo
     */
    private const CORE_REPOSITORY_BRANCHES = ['master', 'main'];

    /**
     * @var backup_manager
     */
    private $backup_manager;

    /**
     * @var updater_manager
     */
    private $updater_mgr;

    /**
     * @var array Lista de backups agrupados
     */
    public $backups;

    /**
     * @var array Información de actualizaciones disponibles
     */
    public $updates;

    /**
     * @var array Información del plugin actualizador
     */
    public $updaterInfo;

    /**
     * @var string Mensaje de éxito
     */
    public $successMessage;

    /**
     * @var string Mensaje de error
     */
    public $errorMessage;

    /**
     * @var fs_plugin_manager
     */
    public $plugin_manager;

    /**
     * @var array|null Estado actual del modo mantenimiento
     */
    public $maintenanceStatus;

    /**
     * @var plugin_downloader
     */
    private $plugin_downloader;

    /**
     * @var string Atributo HTML nonce para etiquetas script (retrocompatibilidad CSP).
     */
    public $script_nonce_attr = '';

    /**
     * @var string Meta tag CSRF precalculado para la vista.
     */
    public $csrf_meta_html = '';

    /**
     * @var string Campo oculto CSRF precalculado para la vista.
     */
    public $csrf_field_html = '';

    /**
     * Constructor - registra la página en el menú admin
     */
    public function __construct()
    {
        parent::__construct(__CLASS__, 'Actualizador', 'admin', TRUE, TRUE);
        $this->maintenanceStatus = $this->buildMaintenanceStatus();
    }

    /**
     * Resumable.js envía parámetros en la query string; promover el token CSRF al POST
     * para que la validación estándar del framework lo reconozca.
     */
    protected function validateCsrf(?string $tokenId = null): bool
    {
        if ($this->request->getMethod() === 'POST' && $this->isChunkUpload()) {
            $hasBodyToken = $this->request->request->has(\FSFramework\Security\CsrfManager::FIELD_NAME)
                || $this->request->request->has('_token');
            $hasHeaderToken = !empty($this->request->headers->get(\FSFramework\Security\CsrfManager::HEADER_NAME));

            if (!$hasBodyToken && !$hasHeaderToken) {
                $queryToken = $this->request->query->get(\FSFramework\Security\CsrfManager::FIELD_NAME);
                if (empty($queryToken)) {
                    $queryToken = $this->request->query->get('_token');
                }
                if (!empty($queryToken)) {
                    $this->request->request->set(\FSFramework\Security\CsrfManager::FIELD_NAME, $queryToken);
                }
            }
        }

        return parent::validateCsrf($tokenId);
    }

    /**
     * Lógica principal del controlador (usuario autenticado)
     */
    protected function private_core()
    {
        require_once __DIR__ . '/../lib/twig_compat.php';
        system_updater_prepare_view_compat($this);

        // Cargar dependencias
        require_once __DIR__ . '/../lib/backup_manager.php';
        require_once __DIR__ . '/../lib/core_updater.php';
        require_once __DIR__ . '/../lib/plugin_downloader.php';
        require_once __DIR__ . '/../lib/updater_manager.php';
        require_once 'base/fs_plugin_manager.php';

        $this->backup_manager = new backup_manager();
        $this->updater_mgr = new updater_manager();
        $this->plugin_downloader = new plugin_downloader();
        $this->plugin_manager = new fs_plugin_manager();

        $this->successMessage = '';
        $this->errorMessage = '';

        $success = $this->getQueryParam('success');
        $error = $this->getQueryParam('error');

        // Procesar acciones
        $this->processActions();

        // Cargar datos
        $this->loadData();

        // Verificar mensajes de éxito o error por parámetro GET después de recalcular el estado.
        if ($success === 'backup') {
            $this->successMessage = 'Copia de seguridad creada correctamente.';
        } elseif ($success === '1') {
            $this->successMessage = 'Restauración completada correctamente.';
        } elseif ($success === 'core-updated') {
            $this->successMessage = 'Núcleo actualizado correctamente.';
        } elseif ($success === 'updater-self-update') {
            $this->successMessage = 'El plugin system_updater se actualizó correctamente.';
        } elseif ($success === 'maintenance-enabled') {
            if (!empty($this->maintenanceStatus['active'])) {
                $this->successMessage = 'Modo mantenimiento activado correctamente.';
            } else {
                $this->errorMessage = 'No se pudo confirmar la activación del modo mantenimiento.';
            }
        } elseif ($success === 'maintenance-disabled') {
            if (empty($this->maintenanceStatus['active'])) {
                $this->successMessage = 'Modo mantenimiento desactivado correctamente.';
            } else {
                $this->errorMessage = 'No se pudo confirmar la desactivación del modo mantenimiento.';
            }
        }

        if ($error === 'updater-self-update') {
            $this->errorMessage = 'No se pudo completar la actualización del plugin system_updater. Se mantuvo la versión anterior.';
        } elseif ($error === 'maintenance-stealth-required') {
            $this->errorMessage = $this->getMaintenanceStealthRequiredMessage();
        } elseif ($error === 'maintenance-failed') {
            $this->errorMessage = 'No se pudo cambiar el estado del modo mantenimiento.';
        } elseif ($error === 'csrf') {
            $this->errorMessage = 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.';
        }
    }

    /**
     * Procesa las acciones del usuario
     */
    private function processActions()
    {
        $action = $this->getQueryParam('action') ?: $this->getPostParam('action');

        if (empty($action)) {
            // Check for Resumable.js chunk upload
            if ($this->isChunkUpload()) {
                $this->handleChunkUpload();
                return;
            }
            return;
        }

        // requireCsrf() no valida nada en GET: sin este filtro un enlace externo
        // podría lanzar cualquier acción. Por GET sólo las consultas.
        if (!$this->request->isMethod('POST') && !in_array($action, ['check_updates', 'operation_warnings'], true)) {
            $this->errorMessage = 'Esta acción solo acepta peticiones POST.';
            $this->new_error_msg($this->errorMessage);
            return;
        }

        switch ($action) {
            case 'prepare_updater_update':
                $this->actionPrepareUpdaterUpdate();
                break;

            case 'update_core':
                $this->actionUpdateCore();
                break;

            case 'update_plugin':
                $pluginName = $this->getQueryParam('plugin');
                if ($pluginName) {
                    $this->actionUpdatePlugin($pluginName);
                }
                break;

            case 'update_all_public_plugins':
                $this->actionUpdateAllPublicPlugins();
                break;

            case 'update_chained_plugins':
                $this->actionUpdateChainedPlugins();
                break;

            case 'resync_plugin_schema':
                $this->actionResyncPluginSchema();
                break;

            case 'review_integrity':
                $this->actionReviewIntegrity();
                break;

            case 'repair_integrity':
                $this->actionRepairIntegrity();
                break;

            case 'create_backup':
                $this->actionCreateBackup();
                break;

            case 'restore_complete':
                $file = $this->getQueryParam('file');
                if ($file) {
                    $this->actionRestore($file, 'complete');
                }
                break;

            case 'restore_database':
                $file = $this->getQueryParam('file');
                if ($file) {
                    $this->actionRestore($file, 'database');
                }
                break;

            case 'restore_files':
                $file = $this->getQueryParam('file');
                if ($file) {
                    $this->actionRestore($file, 'files');
                }
                break;

            case 'delete_backup_group':
                $baseName = $this->getQueryParam('base_name');
                if ($baseName) {
                    $this->actionDeleteBackupGroup($baseName);
                }
                break;

            case 'reinstall_core':
                $this->actionReinstallCore();
                break;
            case 'enable_maintenance':
                $this->actionEnableMaintenance();
                break;

            case 'disable_maintenance':
                $this->actionDisableMaintenance();
                break;

            case 'operation_warnings':
                $this->actionOperationWarnings();
                break;

            case 'upload_core':
                $this->actionUploadCore();
                break;

            case 'check_updates':
                $this->actionCheckUpdates();
                break;
        }
    }

    /**
     * Carga los datos para la vista
     */
    private function loadData()
    {
        $this->maintenanceStatus = $this->buildMaintenanceStatus();

        // Información del actualizador
        $this->updaterInfo = $this->updater_mgr->get_info();

        // Backups agrupados
        $this->backups = $this->backup_manager->list_backups_grouped();

        // Estado local rápido; la comprobación remota se hace por AJAX.
        $this->updates = $this->buildInitialUpdates();
    }

    /**
     * Estado inicial de actualizaciones sin peticiones remotas.
     *
     * @return array<string, mixed>
     */
    private function buildInitialUpdates(): array
    {
        return [
            'updater' => false,
            'updater_pending' => $this->updater_mgr->get_pending_self_update(),
            'core' => false,
            'core_new_version' => '',
            'plugins' => [],
            'public_plugin_updates' => [],
            'checked' => false,
            'partial' => false,
        ];
    }

    /**
     * Construye el estado del modo mantenimiento sin depender del resto de datos de la página.
     *
     * @return array
     */
    private function buildMaintenanceStatus()
    {
        if (!system_updater_maintenance_mode_available()) {
            return [
                'available' => false,
                'active' => false,
                'forced' => false,
                'message' => '',
                'lock_file' => '',
                'state' => null,
                'stealth' => [
                    'enabled' => false,
                    'param_name' => '',
                    'param_value' => '',
                    'ready' => false,
                ],
            ];
        }

        $state = fs_maintenance_mode::readLockState();
        $forced = fs_maintenance_mode::isForced();
        $active = $forced;

        if (is_array($state)) {
            $rawActive = $state['active'] ?? true;
            if (is_bool($rawActive)) {
                $active = $active || $rawActive;
            } elseif (is_numeric($rawActive)) {
                $active = $active || ((int) $rawActive !== 0);
            } else {
                $active = $active || !in_array(strtolower(trim((string) $rawActive)), ['', '0', 'false', 'off', 'no'], true);
            }
        }

        return [
            'available' => true,
            'active' => $active,
            'forced' => $forced,
            'message' => fs_maintenance_mode::message(),
            'lock_file' => fs_maintenance_mode::lockFilePath(),
            'state' => $state,
            'stealth' => fs_maintenance_mode::stealthAccessStatus(),
        ];
    }

    private function isStealthAccessReady()
    {
        if (!system_updater_maintenance_mode_available()) {
            return true;
        }

        return !system_updater_maintenance_stealth_required();
    }

    private function getMaintenanceStealthRequiredMessage()
    {
        return system_updater_maintenance_stealth_required_message();
    }

    /**
     * Verifica actualizaciones disponibles del core y plugins
     * 
     * @return array
     */
    private function checkUpdates()
    {
        $deadline = microtime(true) + 10.0;

        $updates = [
            'updater' => false,
            'updater_pending' => $this->updater_mgr->get_pending_self_update(),
            'core' => false,
            'core_new_version' => '',
            'plugins' => [],
            'partial' => false,
        ];

        // Comprobar actualización del actualizador
        if (microtime(true) < $deadline) {
            $updaterUpdate = $this->updater_mgr->check_for_updates();
            if ($updaterUpdate && isset($updaterUpdate['available']) && $updaterUpdate['available']) {
                $updates['updater'] = $updaterUpdate;
            }
        } else {
            $updates['partial'] = true;
        }

        // Comprobar actualizaciones de plugins instalados (públicos y privados)
        if (microtime(true) < $deadline) {
            $updates['plugins'] = $this->plugin_downloader->getAvailableUpdates(
                $this->plugin_manager->installed(),
                (string) $this->plugin_manager->version
            );
        } else {
            $updates['partial'] = true;
        }

        // Comprobar actualización del core
        // El core se compara contra la versión remota del repositorio
        if (microtime(true) < $deadline) {
            $coreUpdate = $this->checkCoreUpdate();
            if ($coreUpdate) {
                $updates['core'] = true;
                $updates['core_new_version'] = $coreUpdate;
            }
        } else {
            $updates['partial'] = true;
        }

        $currentCoreVersion = (string) $this->plugin_manager->version;
        $targetCoreVersion = $updates['core'] ? (string) $updates['core_new_version'] : '';

        require_once __DIR__ . '/../lib/plugin_compatibility_checker.php';
        $updates['plugins'] = plugin_compatibility_checker::enrichPluginUpdatesWithCoreCompatibility(
            $updates['plugins'],
            $currentCoreVersion,
            $targetCoreVersion
        );
        $updates['public_plugin_updates'] = array_values(array_filter(
            $updates['plugins'],
            static fn(array $item): bool => ($item['source'] ?? '') === 'public'
        ));
        $updates['ready_plugin_updates'] = array_values(array_filter(
            $updates['plugins'],
            static fn(array $item): bool => ($item['update_status'] ?? '') === 'ready'
        ));
        $updates['chained_plugin_updates'] = array_values(array_filter(
            $updates['plugins'],
            static fn(array $item): bool => ($item['update_status'] ?? '') === 'blocked_by_core'
                && !empty($item['compatible_with_target_core'])
        ));
        $updates['has_chained_update_plan'] = $updates['core'] && $updates['chained_plugin_updates'] !== [];

        return $updates;
    }

    /**
     * @param list<string> $pluginNames
     *
     * @return list<string>
     */
    private function filterReadyPluginUpdates(array $pluginNames): array
    {
        require_once __DIR__ . '/../lib/plugin_compatibility_checker.php';

        $readyNames = [];
        $coreVersion = (string) $this->plugin_manager->version;
        $targetCoreVersion = $this->checkCoreUpdate() ?: '';

        foreach (plugin_compatibility_checker::enrichPluginUpdatesWithCoreCompatibility(
            $this->plugin_downloader->getAvailableUpdates($this->plugin_manager->installed(), $coreVersion),
            $coreVersion,
            (string) $targetCoreVersion
        ) as $plugin) {
            if (($plugin['update_status'] ?? '') === 'ready') {
                $readyNames[] = (string) ($plugin['name'] ?? '');
            }
        }

        $readyNames = array_values(array_filter($readyNames, static fn(string $name): bool => $name !== ''));

        return array_values(array_intersect($pluginNames, $readyNames));
    }

    /**
     * Comprueba si hay una actualización del core disponible
     * 
     * @return string|false Nueva versión disponible o false
     */
    /** @var string|false|null Per-request cache: each fetch can take up to 6 s. */
    private $coreUpdateCache = null;

    private function checkCoreUpdate()
    {
        if ($this->coreUpdateCache === null) {
            $this->coreUpdateCache = $this->resolveCoreUpdate();
        }

        return $this->coreUpdateCache;
    }

    private function resolveCoreUpdate()
    {
        $remoteVersion = $this->fetchRemoteCoreVersion();

        if ($remoteVersion === '') {
            return false;
        }

        $localVersion = $this->plugin_manager->version;

        if (!empty($remoteVersion) && $this->isRemoteVersionNewer($remoteVersion, (string) $localVersion)) {
            return $remoteVersion;
        }

        return false;
    }

    /**
     * Determina si la versión remota es más nueva que la local.
     *
     * @param string $remoteVersion
     * @param string $localVersion
     *
     * @return bool
     */
    private function isRemoteVersionNewer($remoteVersion, $localVersion)
    {
        $remote = $this->normalizeVersion($remoteVersion);
        $local = $this->normalizeVersion($localVersion);

        if ($remote === '' || $local === '') {
            return false;
        }

        return version_compare($remote, $local, '>');
    }

    /**
     * Obtiene la versión remota del núcleo desde GitHub usando varios endpoints.
     *
     * @return string
     */
    private function fetchRemoteCoreVersion()
    {
        $urls = [
            'https://raw.githubusercontent.com/eltictacdicta/fs-framework/master/VERSION',
            'https://raw.githubusercontent.com/eltictacdicta/fs-framework/refs/heads/master/VERSION',
            'https://raw.githubusercontent.com/eltictacdicta/fs-framework/main/VERSION',
            'https://raw.githubusercontent.com/eltictacdicta/fs-framework/refs/heads/main/VERSION',
            'https://api.github.com/repos/eltictacdicta/fs-framework/contents/VERSION?ref=master',
            'https://api.github.com/repos/eltictacdicta/fs-framework/contents/VERSION?ref=main',
        ];

        $deadline = microtime(true) + 6.0;

        foreach ($urls as $url) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $payload = @fs_file_get_contents($url, 4);
            $version = $this->extractVersionFromRemotePayload($payload);
            if ($version !== '') {
                return $version;
            }
        }

        return '';
    }

    /**
     * Extrae una versión válida desde la respuesta remota.
     *
     * @param string|false $payload
     *
     * @return string
     */
    private function extractVersionFromRemotePayload($payload)
    {
        if ($payload === false || $payload === 'ERROR' || $payload === null) {
            return '';
        }

        $content = trim((string) $payload);
        if ($content === '') {
            return '';
        }

        if ($content[0] === '{') {
            $json = json_decode($content, true);
            if (json_last_error() === JSON_ERROR_NONE && isset($json['content'])) {
                $decoded = base64_decode((string) $json['content'], true);
                if ($decoded !== false) {
                    $content = trim($decoded);
                }
            }
        }

        return $this->normalizeVersion($content);
    }

    /**
     * Normaliza una versión para compararla con version_compare().
     *
     * @param string $version
     *
     * @return string
     */
    private function normalizeVersion($version)
    {
        if (function_exists('fs_normalize_plugin_version')) {
            return fs_normalize_plugin_version((string) $version);
        }

        $version = trim((string) $version);
        if ($version === '') {
            return '';
        }

        if (preg_match('/^v/i', $version)) {
            $version = ltrim(substr($version, 1));
        }

        if (preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $matches)) {
            return $matches[1] . '.' . $matches[2] . '.' . $matches[3];
        }

        if (preg_match('/^(\d+)\.(\d+)$/', $version, $matches)) {
            return $matches[1] . '.' . $matches[2] . '.0';
        }

        if (preg_match('/^(\d+)$/', $version, $matches)) {
            return $matches[1] . '.0.0';
        }

        if (preg_match('/v?(\d+(?:\.\d+)+)/i', $version, $matches)) {
            return $matches[1];
        }

        return $version;
    }

    /**
     * Acción: Actualizar el núcleo
     */
    private function actionUpdateCore()
    {
        $createBackup = $this->getQueryParam('create_backup', $this->getPostParam('create_backup', '1')) !== '0';
        $coreUpdater = new core_updater(FS_FOLDER);
        $result = $coreUpdater->update_core($createBackup);

        if (!empty($result['success'])) {
            $this->plugin_manager = new fs_plugin_manager();
            $this->successMessage = $result['message'];

            if ($this->isAjax()) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'message' => $this->successMessage,
                    'installed_version' => $result['installed_version'] ?? '',
                ]);
                exit;
            }

            $this->new_message($this->successMessage);
            $this->maintenanceStatus = $this->buildMaintenanceStatus();
            return;
        }

        $errors = $result['errors'] ?? $coreUpdater->get_errors();
        $this->errorMessage = !empty($errors)
            ? implode(', ', $errors)
            : 'Error al actualizar el núcleo.';

        if ($this->isAjax()) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $this->errorMessage]);
            exit;
        }

        $this->new_error_msg($this->errorMessage);
    }

    /**
     * Acción: Actualizar un plugin
     * 
     * @param string $pluginName
     */
    private function actionUpdatePlugin($pluginName)
    {
        if (!$this->requireCsrf()) {
            $this->errorMessage = 'Token CSRF inválido. Recarga la página e inténtalo de nuevo.';
            $this->new_error_msg($this->errorMessage);
            return;
        }

        if (system_updater_maintenance_stealth_required()) {
            $this->new_advice($this->getMaintenanceStealthRequiredMessage());
        }

        if (!system_updater_begin_maintenance([
            'message' => 'Actualización del plugin ' . $pluginName . ' en curso.',
            'source' => 'system_updater.plugin_update',
            'plugin' => $pluginName,
            'retry_after' => 180,
        ])) {
            $this->errorMessage = 'No se pudo activar el modo mantenimiento antes de actualizar el plugin ' . $pluginName . '.';
            $this->new_error_msg($this->errorMessage);
            return;
        }

        try {
            if ($this->updateInstalledPlugin($pluginName)) {
                return;
            }

            $this->errorMessage = "No se pudo encontrar la actualización para $pluginName.";
            $this->new_error_msg($this->errorMessage);
        } finally {
            system_updater_end_maintenance();
        }
    }

    /**
     * Actualiza todos los plugins públicos con versión remota pendiente.
     */
    private function actionUpdateAllPublicPlugins()
    {
        if (!$this->requireCsrf()) {
            $this->errorMessage = 'Token CSRF inválido. Recarga la página e inténtalo de nuevo.';
            $this->new_error_msg($this->errorMessage);
            return;
        }

        require_once __DIR__ . '/../lib/plugin_compatibility_checker.php';

        $pending = array_values(array_filter(
            plugin_compatibility_checker::enrichPluginUpdatesWithCoreCompatibility(
                $this->plugin_downloader->getAvailableUpdates(
                    $this->plugin_manager->installed(),
                    (string) $this->plugin_manager->version
                ),
                (string) $this->plugin_manager->version,
                (string) ($this->checkCoreUpdate() ?: '')
            ),
            static fn(array $item): bool => ($item['source'] ?? '') === 'public'
                && ($item['update_status'] ?? '') === 'ready'
        ));

        if ($pending === []) {
            $this->new_advice('No hay plugins públicos pendientes de actualizar.');
            return;
        }

        if (system_updater_maintenance_stealth_required()) {
            $this->new_advice($this->getMaintenanceStealthRequiredMessage());
        }

        if (!system_updater_begin_maintenance([
            'message' => 'Actualización masiva de plugins públicos en curso.',
            'source' => 'system_updater.public_plugins_batch_update',
            'retry_after' => 300,
        ])) {
            $this->errorMessage = 'No se pudo activar el modo mantenimiento antes de actualizar los plugins.';
            $this->new_error_msg($this->errorMessage);
            return;
        }

        // Orden deps-first: dependencias instaladas antes que sus dependientes,
        // incluyendo dependencias transitivas fuera del lote (PU-04).
        $pendingNames = array_values(array_filter(
            array_map(static fn(array $item): string => (string) ($item['name'] ?? ''), $pending),
            static fn(string $name): bool => $name !== ''
        ));
        $orderedNames = PluginUpdateOrderer::order($pendingNames, $this->catalogRequirementsFn());

        $updated = [];
        $failed = [];

        try {
            foreach ($orderedNames as $name) {
                if (!$this->updateInstalledPlugin($name)) {
                    $failed[] = $name;
                    continue;
                }

                $updated[] = $name;
            }
        } finally {
            system_updater_end_maintenance();
        }

        if ($updated !== []) {
            $this->successMessage = 'Plugins actualizados: ' . implode(', ', $updated) . '.';
            $this->new_message($this->successMessage);
        }

        if ($failed !== []) {
            $this->errorMessage = 'No se pudieron actualizar: ' . implode(', ', $failed) . '.';
            $this->new_error_msg($this->errorMessage);
        }
    }

    /**
     * Actualiza en lote plugins pendientes tras una actualización del núcleo (PU-08).
     */
    private function actionUpdateChainedPlugins(): void
    {
        header('Content-Type: application/json; charset=UTF-8');

        if (!$this->requireCsrf()) {
            echo json_encode([
                'success' => false,
                'message' => 'Token CSRF inválido. Recarga la página e inténtalo de nuevo.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $requested = $this->getPostParam('plugins', []);
        if (!is_array($requested)) {
            $requested = array_filter(array_map('trim', explode(',', (string) $requested)));
        }

        $requested = array_values(array_filter(
            array_map(static fn($name): string => trim((string) $name), $requested),
            static fn(string $name): bool => $name !== ''
        ));

        if ($requested === []) {
            echo json_encode([
                'success' => false,
                'message' => 'No se indicaron plugins para actualizar.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $toUpdate = $this->filterReadyPluginUpdates($requested);
        if ($toUpdate === []) {
            echo json_encode([
                'success' => false,
                'message' => 'Ninguno de los plugins solicitados puede actualizarse con la versión actual del núcleo.',
                'updated' => [],
                'failed' => $requested,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Orden deps-first con la misma semántica que el lote público (PU-08):
        // dependencias instaladas transitivas incluidas, ciclos con advertencia
        // y orden original, dependencias ausentes omitidas.
        $toUpdate = PluginUpdateOrderer::order($toUpdate, $this->catalogRequirementsFn());

        if (system_updater_maintenance_stealth_required()) {
            // Respuesta JSON: el aviso se muestra en cliente si hace falta.
        }

        if (!system_updater_begin_maintenance([
            'message' => 'Actualización conjunta de plugins tras actualizar el núcleo.',
            'source' => 'system_updater.chained_plugin_update',
            'retry_after' => 300,
        ])) {
            echo json_encode([
                'success' => false,
                'message' => 'No se pudo activar el modo mantenimiento.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $updated = [];
        $failed = [];

        try {
            foreach ($toUpdate as $pluginName) {
                if ($this->updateInstalledPlugin($pluginName)) {
                    $updated[] = $pluginName;
                    continue;
                }

                $failed[] = $pluginName;
            }
        } finally {
            system_updater_end_maintenance();
        }

        $skipped = array_values(array_diff($requested, $toUpdate));
        if ($skipped !== []) {
            $failed = array_values(array_unique(array_merge($failed, $skipped)));
        }

        echo json_encode([
            'success' => $updated !== [],
            'message' => $updated !== []
                ? 'Plugins actualizados: ' . implode(', ', $updated) . '.'
                : 'No se pudo actualizar ningún plugin.',
            'updated' => $updated,
            'failed' => $failed,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * Re-sincroniza el esquema BD de los plugins instalados (PU-10).
     *
     * Devuelve JSON {success, updated, failed, messages}. Con &plugin=X
     * re-sincroniza un único plugin (resolviendo sus dependencias instaladas).
     */
    private function actionResyncPluginSchema()
    {
        header('Content-Type: application/json; charset=UTF-8');

        try {
            if (!$this->requireCsrf()) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Token CSRF inválido. Recarga la página e inténtalo de nuevo.',
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $plugin = $this->getPostParam('plugin');
            if (!is_string($plugin) || trim($plugin) === '') {
                $plugin = $this->getQueryParam('plugin');
            }
            $only = is_string($plugin) && trim($plugin) !== '' ? trim($plugin) : null;

            $result = PluginSchemaResyncer::resyncInstalled($this->plugin_manager, $only);

            echo json_encode([
                'success' => $result['success'],
                'message' => $result['success']
                    ? 'Esquema sincronizado correctamente para: ' . implode(', ', $result['updated']) . '.'
                    : 'No se pudo sincronizar el esquema de: ' . implode(', ', $result['failed']) . '.',
                'updated' => $result['updated'],
                'failed' => $result['failed'],
                'messages' => $result['messages'],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => 'Error al re-sincronizar el esquema: ' . $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * «Revisar y corregir», paso 1: informe sin cambios del esquema (núcleo y
     * plugins activos) y de las comprobaciones de datos de cada plugin.
     * JSON {success, items: list<{origen, tipo, tabla, mensaje, sql}>}.
     */
    private function actionReviewIntegrity()
    {
        header('Content-Type: application/json; charset=UTF-8');

        try {
            if (!$this->requireCsrf()) {
                echo json_encode(['success' => false, 'message' => 'Token CSRF inválido. Recarga la página e inténtalo de nuevo.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $items = PluginIntegrityReviewer::review(array_values($GLOBALS['plugins'] ?? []), FS_FOLDER);
            echo json_encode(['success' => true, 'items' => $items], JSON_UNESCAPED_UNICODE);
            exit;
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'message' => 'Error al revisar: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * «Revisar y corregir», paso 2: sincroniza las tablas del núcleo y re-sincroniza
     * los plugins activos (tablas + migraciones de Init). Los instalados pero no
     * activos no se tocan: crearles tablas resucitaría tablas ya migradas.
     * JSON {success, messages}.
     */
    private function actionRepairIntegrity()
    {
        header('Content-Type: application/json; charset=UTF-8');

        try {
            if (!$this->requireCsrf()) {
                echo json_encode(['success' => false, 'message' => 'Token CSRF inválido. Recarga la página e inténtalo de nuevo.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            require_once FS_FOLDER . '/base/fs_schema.php';
            $core = \fs_schema::syncPluginTables(FS_FOLDER . '/model/table');
            $messages = array_map(static fn (string $e): string => 'Núcleo: ' . $e, $core['errors']);

            $result = PluginSchemaResyncer::resyncInstalled(
                $this->plugin_manager,
                null,
                null,
                null,
                array_values($GLOBALS['plugins'] ?? [])
            );
            $messages = array_merge($messages, $result['messages']);

            echo json_encode(['success' => $messages === [], 'messages' => $messages], JSON_UNESCAPED_UNICODE);
            exit;
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'messages' => ['Error al corregir: ' . $e->getMessage()]], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * Devuelve (una sola vez) la función de requisitos respaldada por el
     * catálogo remoto, para que el orden de actualización y la visibilidad de
     * dependencias funcionen con plugins aún no instalados localmente (D4).
     *
     * @return callable(string): array
     */
    private function catalogRequirementsFn(): callable
    {
        static $fn = null;
        if ($fn === null) {
            $fn = static fn(string $n): array => \FSFramework\Core\Plugin\PluginInstallProviderRegistry::get()->getDirectRequirements($n);
        }

        return $fn;
    }

    /**
     * @return bool
     */
    private function updateInstalledPlugin(string $pluginName): bool
    {
        require_once __DIR__ . '/../lib/plugin_compatibility_checker.php';

        $wasEnabled = $this->plugin_manager->is_plugin_enabled($pluginName);
        $coreVersion = (string) $this->plugin_manager->version;

        $publicEntry = $this->plugin_downloader->findPublicEntryByName($pluginName);
        if (is_array($publicEntry) && isset($publicEntry['id'])) {
            // La actualización efectiva puede ser un release histórico resuelto
            // (punta de rama incompatible, release compatible). La decisión de
            // compatibilidad usa los límites de ese release, no los de la punta.
            $resolvedEntry = $this->plugin_downloader->findPublicUpdateByName(
                $pluginName,
                $this->plugin_manager->installed(),
                $coreVersion
            );

            if (!$this->assertRemotePluginCompatible($pluginName, $publicEntry, $coreVersion, $resolvedEntry)) {
                return false;
            }

            // Propagación del ZIP del release histórico resuelto: si la entrada
            // viene del historial (`resolved_from_history`) y tiene `zip_link`
            // utilizable, se pasa como override; en cualquier otro caso el
            // override es null y `download()` mantiene su comportamiento actual.
            $zipUrlOverride = $this->resolvedHistoryZipOverride($resolvedEntry);

            // Visibilidad de dependencias en memoria durante download() →
            // syncPluginDatabaseSchema() para que los XMLs de tablas resuelvan
            // aunque la dependencia esté desactivada (PU-09).
            $downloaded = PluginSchemaResyncer::withDependencyVisibility(
                $pluginName,
                fn(): bool => $this->plugin_downloader->download((int) $publicEntry['id'], $zipUrlOverride),
                $this->catalogRequirementsFn()
            );
            if (!$downloaded) {
                return false;
            }

            $this->reportPluginSchemaSyncAdvisories();

            if ($wasEnabled && !$this->plugin_manager->is_plugin_enabled($pluginName)) {
                if (!$this->plugin_manager->enable($pluginName)) {
                    $this->errorMessage = "Plugin $pluginName actualizado, pero no se pudo habilitar.";
                    $this->new_error_msg($this->errorMessage);
                    return true;
                }
            }

            $this->successMessage = $wasEnabled
                ? "Plugin $pluginName actualizado correctamente."
                : "Plugin $pluginName actualizado correctamente.";
            $this->new_message($this->successMessage);
            return true;
        }

        if ($this->plugin_downloader->is_private_plugins_enabled()) {
            // Simetría con el camino público: si la entrada privada proviene del
            // historial resuelto, la compatibilidad y el ZIP usan ese release.
            $resolvedEntry = $this->plugin_downloader->findPublicUpdateByName(
                $pluginName,
                $this->plugin_manager->installed(),
                $coreVersion
            );
            if (($resolvedEntry['source'] ?? '') !== 'private') {
                $resolvedEntry = null;
            }

            foreach ($this->plugin_downloader->private_downloads() as $remote) {
                if (($remote['nombre'] ?? '') !== $pluginName || !isset($remote['id'])) {
                    continue;
                }

                if (!$this->assertRemotePluginCompatible($pluginName, $remote, $coreVersion, $resolvedEntry)) {
                    return false;
                }

                $zipUrlOverride = $this->resolvedHistoryZipOverride($resolvedEntry);

                $downloaded = PluginSchemaResyncer::withDependencyVisibility(
                    $pluginName,
                    fn(): bool => $this->plugin_downloader->download_private($remote['id'], $zipUrlOverride),
                    $this->catalogRequirementsFn()
                );
                if (!$downloaded) {
                    return false;
                }

                $this->reportPluginSchemaSyncAdvisories();

                if ($wasEnabled && !$this->plugin_manager->is_plugin_enabled($pluginName)) {
                    if (!$this->plugin_manager->enable($pluginName)) {
                        $this->errorMessage = "Plugin $pluginName actualizado, pero no se pudo habilitar.";
                        $this->new_error_msg($this->errorMessage);
                        return true;
                    }
                }

                $this->successMessage = $wasEnabled
                    ? "Plugin $pluginName actualizado correctamente."
                    : "Plugin $pluginName actualizado correctamente.";
                $this->new_message($this->successMessage);
                return true;
            }
        }

        return false;
    }

    /**
     * Devuelve el `zip_link` de un release histórico resuelto, o null cuando la
     * actualización proviene del camino de punta de rama (sin historial, sin
     * release resuelto o sin `zip_link` utilizable).
     *
     * @param array<string, mixed>|null $resolvedEntry
     */
    private function resolvedHistoryZipOverride(?array $resolvedEntry): ?string
    {
        if ($resolvedEntry === null || ($resolvedEntry['resolved_from_history'] ?? false) !== true) {
            return null;
        }

        $zipLink = trim((string) ($resolvedEntry['zip_link'] ?? ''));

        return $zipLink !== '' ? $zipLink : null;
    }

    /**
     * Muestra avisos de sincronización de esquema tras descargar/actualizar un plugin.
     */
    private function reportPluginSchemaSyncAdvisories(): void
    {
        foreach ($this->plugin_downloader->get_errors() as $error) {
            if (str_starts_with($error, 'Esquema BD')) {
                $this->new_advice($error);
            }
        }
    }

    /**
     * Valida que una actualización pueda aplicarse contra el núcleo actual.
     *
     * Si `$resolvedEntry` proviene del historial (`resolved_from_history`), la
     * decisión se toma con los límites del release resuelto; si no, con los de
     * la punta de rama (`$remoteEntry`), preservando el comportamiento previo.
     *
     * @param array<string, mixed> $remoteEntry Fila del catálogo en la punta de rama
     * @param array<string, mixed>|null $resolvedEntry Entrada de actualización resuelta (opcional)
     */
    private function assertRemotePluginCompatible(
        string $pluginName,
        array $remoteEntry,
        string $coreVersion,
        ?array $resolvedEntry = null
    ): bool {
        $evaluation = plugin_compatibility_checker::evaluateUpdateEntryForCore(
            $coreVersion,
            $resolvedEntry ?? [],
            $remoteEntry
        );

        if ($evaluation['compatible']) {
            return true;
        }

        $boundsSource = (($resolvedEntry['resolved_from_history'] ?? false) === true)
            ? $resolvedEntry
            : $remoteEntry;

        $hint = '';
        $targetCore = $this->checkCoreUpdate();
        if ($targetCore) {
            $targetEval = plugin_compatibility_checker::classifyPluginUpdateAgainstCore(
                $coreVersion,
                (string) $targetCore,
                plugin_compatibility_checker::boundsFromCatalogEntry($boundsSource)
            );
            if ($targetEval['blocked_by_core']) {
                $hint = ' Actualiza primero el núcleo a v' . $targetCore . '.';
            }
        }

        $this->errorMessage = 'No se puede actualizar ' . $pluginName . ': la versión remota '
            . ($evaluation['message'] ?? 'no es compatible con el núcleo actual (v' . $coreVersion . ').')
            . $hint;
        $this->new_error_msg($this->errorMessage);

        return false;
    }

    /**
     * @return array<string, array{min_version: string, max_version: string}>
     */
    private function buildPendingRemoteBoundsMap(): array
    {
        $map = [];

        foreach ($this->plugin_downloader->getAvailableUpdates(
            $this->plugin_manager->installed(),
            (string) $this->plugin_manager->version
        ) as $update) {
            $name = (string) ($update['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $map[$name] = plugin_compatibility_checker::normalizeBounds($update);
        }

        return $map;
    }

    /**
     * Acción: Preparar la autoactualización del plugin y delegar el swap en updater.php.
     */
    private function actionPrepareUpdaterUpdate()
    {
        try {
            $pending = $this->updater_mgr->get_pending_self_update();
            if ($pending && !empty($pending['finalize_url'])) {
                while (ob_get_level()) {
                    ob_end_clean();
                }
                header('Location: ' . $pending['finalize_url']);
                exit;
            }

            $result = $this->updater_mgr->prepare_self_update();
            if (!$result || empty($result['finalize_url'])) {
                $errors = $this->updater_mgr->get_errors();
                $this->errorMessage = 'No se pudo preparar la actualización del actualizador.';
                if (!empty($errors)) {
                    $this->errorMessage .= ' ' . implode(' ', $errors);
                }
                error_log('system_updater: prepare_self_update failed: ' . $this->errorMessage);
                $this->new_error_msg($this->errorMessage);
                return;
            }

            while (ob_get_level()) {
                ob_end_clean();
            }
            header('Location: ' . $result['finalize_url']);
            exit;
        } catch (\Throwable $e) {
            $this->errorMessage = 'No se pudo preparar la actualización del actualizador. ' . $e->getMessage();
            error_log('system_updater: prepare_self_update exception: ' . $e->getMessage());
            $this->new_error_msg($this->errorMessage);
        }
    }

    /**
     * Acción: Crear copia de seguridad
     */
    private function actionCreateBackup()
    {
        $result = $this->backup_manager->create_backup();

        if (isset($result['complete']) && $result['complete']['success']) {
            $msg = 'Copia de seguridad creada correctamente.';
            if ($this->isAjax()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => $msg]);
                exit;
            }
            $this->successMessage = $msg;
            $this->new_message($this->successMessage);
        } else {
            $msg = 'Error al crear la copia de seguridad: ' . implode(', ', $this->backup_manager->get_errors());
            if ($this->isAjax()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $msg]);
                exit;
            }
            $this->errorMessage = $msg;
            $this->new_error_msg($this->errorMessage);
        }
    }

    /**
     * Acción: Restaurar copia de seguridad
     * 
     * @param string $file
     * @param string $type (complete, database, files)
     */
    private function actionRestore($file, $type)
    {
        $result = null;

        switch ($type) {
            case 'complete':
                $result = $this->backup_manager->restore_complete($file);
                break;
            case 'database':
                $result = $this->backup_manager->restore_database($file);
                break;
            case 'files':
                $result = $this->backup_manager->restore_files($file);
                break;
        }

        if ($result && $result['success']) {
            $this->successMessage = 'Restauración completada correctamente.';
            $this->new_message($this->successMessage);
        } else {
            $errors = $this->backup_manager->get_errors();
            $this->errorMessage = 'Error en la restauración: ' . implode(', ', $errors);
            $this->new_error_msg($this->errorMessage);
        }
    }

    /**
     * Acción: Eliminar grupo de backups
     * 
     * @param string $baseName
     */
    private function actionDeleteBackupGroup($baseName)
    {
        $result = $this->backup_manager->delete_backup_group($baseName);

        if ($result['success']) {
            $msg = 'Grupo de copias de seguridad eliminado correctamente.';
            if ($this->isAjax()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => $msg]);
                exit;
            }
            $this->successMessage = $msg;
            $this->new_message($this->successMessage);
        } else {
            $msg = 'Error al eliminar las copias de seguridad: ' . implode(', ', $result['errors'] ?? []);
            if ($this->isAjax()) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $msg]);
                exit;
            }
            $this->errorMessage = $msg;
            $this->new_error_msg($this->errorMessage);
        }
    }

    /**
     * Acción: Reinstalar el núcleo (forzar descarga)
     */
    private function actionReinstallCore()
    {
        $this->actionUpdateCore();
    }

    /**
     * Acción: activar manualmente el modo mantenimiento.
     */
    private function actionEnableMaintenance()
    {
        if (!$this->requireCsrf()) {
            header('Location: ' . $this->url() . '&error=csrf');
            exit;
        }

        if (!system_updater_maintenance_mode_available()) {
            header('Location: ' . $this->url());
            exit;
        }

        if (!$this->isStealthAccessReady()) {
            $this->new_advice($this->getMaintenanceStealthRequiredMessage());
        }

        $message = trim((string) $this->getPostParam('maintenance_message', ''));
        if ($message === '') {
            $message = 'Mantenimiento activado manualmente desde system_updater.';
        }

        $retryAfter = (int) $this->getPostParam('retry_after', '300');
        if ($retryAfter <= 0) {
            $retryAfter = 300;
        }

        if (system_updater_begin_maintenance([
            'message' => $message,
            'source' => 'system_updater.manual',
            'retry_after' => $retryAfter,
        ])) {
            header('Location: ' . $this->url() . '&success=maintenance-enabled');
            exit;
        }

        header('Location: ' . $this->url() . '&error=maintenance-failed');
        exit;
    }

    /**
     * Acción AJAX: comprobar actualizaciones remotas del núcleo y plugins.
     */
    private function actionCheckUpdates(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        $this->requireAjaxCsrf();

        try {
            $updates = $this->checkUpdates();
            $updates['checked'] = true;
            $updaterInfo = $this->updater_mgr->get_info();

            echo json_encode([
                'success' => true,
                'updates' => $updates,
                'meta' => [
                    'core_version' => (string) $this->plugin_manager->version,
                    'updater_version' => (string) ($updaterInfo['version'] ?? ''),
                ],
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $exception) {
            echo json_encode([
                'success' => false,
                'message' => $exception->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
        }

        exit;
    }

    /**
     * Acción AJAX: sube un ZIP del núcleo para instalarlo sin red (sin egress).
     */
    private function actionUploadCore()
    {
        header('Content-Type: application/json; charset=UTF-8');
        $this->requireAjaxCsrf();

        if (!isset($_FILES['core_zip']) || (int) ($_FILES['core_zip']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'No se recibió ningún archivo .zip.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $name = (string) ($_FILES['core_zip']['name'] ?? '');
        if (strtolower((string) pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Solo se permiten archivos .zip.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (!class_exists('ZipArchive')) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'La extensión ZIP no está disponible en el servidor.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $dir = rtrim((string) FS_FOLDER, '/') . '/tmp/core_upload';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'No se pudo preparar el directorio de subida.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $target = $dir . '/core.zip';
        if (!@move_uploaded_file((string) $_FILES['core_zip']['tmp_name'], $target)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'No se pudo guardar el ZIP subido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (!$this->uploadedZipLooksLikeCore($target)) {
            @unlink($target);
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'El ZIP no parece un núcleo FSFramework (no contiene VERSION ni index.php).'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        echo json_encode([
            'success' => true,
            'message' => 'ZIP del núcleo subido correctamente (' . number_format(((float) filesize($target)) / 1048576, 1) . ' MB).',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function uploadedZipLooksLikeCore(string $zipPath): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return false;
        }

        $found = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string) $zip->getNameIndex($i);
            if (preg_match('#(^|/)(VERSION|index\.php)$#', $entry) === 1) {
                $found = true;
                break;
            }
        }
        $zip->close();

        return $found;
    }

    /**
     * Acción AJAX: advertencias antes de operaciones delicadas.
     */
    private function actionOperationWarnings()
    {
        header('Content-Type: application/json; charset=UTF-8');
        $this->requireAjaxCsrf();

        require_once __DIR__ . '/../lib/plugin_compatibility_checker.php';

        try {
            $excludeNick = is_object($this->user) ? trim((string) ($this->user->nick ?? '')) : '';
            $warnings = system_updater_get_operation_warnings($excludeNick);

            $context = trim((string) $this->getQueryParam('context', ''));
            $targetCoreVersion = trim((string) $this->getQueryParam('target_core_version', ''));
            if ($context === 'core_update' && $targetCoreVersion !== '') {
                $warnings = array_merge(
                    $warnings,
                    plugin_compatibility_checker::getCoreUpdateWarnings(
                        $targetCoreVersion,
                        $GLOBALS['plugins'] ?? [],
                        null,
                        $this->buildPendingRemoteBoundsMap()
                    )
                );
            }

            echo json_encode([
                'success' => true,
                'warnings' => $warnings,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $exception) {
            echo json_encode([
                'success' => false,
                'message' => $exception->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
        }

        exit;
    }

    /**
     * Acción: desactivar manualmente el modo mantenimiento.
     */
    private function actionDisableMaintenance()
    {
        if (!$this->requireCsrf()) {
            header('Location: ' . $this->url() . '&error=csrf');
            exit;
        }

        if (!system_updater_maintenance_mode_available()) {
            header('Location: ' . $this->url());
            exit;
        }

        system_updater_end_maintenance();
        header('Location: ' . $this->url() . '&success=maintenance-disabled');
        exit;
    }

    /**
     * Comprueba si la petición es una subida de chunk (Resumable.js)
     * 
     * @return bool
     */
    private function isChunkUpload()
    {
        return (
            isset($_FILES['file']) ||
            (isset($_GET['resumableChunkNumber']) || isset($_POST['resumableChunkNumber']))
        );
    }

    /**
     * Maneja la subida de archivos por chunks (Resumable.js)
     */
    private function handleChunkUpload()
    {
        // Cargar la librería de subida segura por chunks si existe
        if (file_exists(FS_FOLDER . '/base/fs_secure_chunked_upload.php')) {
            require_once FS_FOLDER . '/base/fs_secure_chunked_upload.php';

            $uploader = new fs_secure_chunked_upload(
                $this->backup_manager->get_backup_path() . DIRECTORY_SEPARATOR,
                ['zip'],
                2048,
                'admin_updater',
                (isset($this->user) && isset($this->user->nick)) ? $this->user->nick : 'system'
            );

            $uploader->on_complete(function ($finalPath, $filename, $filesize, $params, $user) {
                $this->successMessage = 'Archivo de backup subido correctamente: ' . $filename;
                $this->new_message($this->successMessage);
            });

            $result = $uploader->handle_chunk();
            fs_secure_chunked_upload::send_json_response($result);
            exit;
        }

        // Fallback: manejo básico de chunks
        $this->handleChunkUploadBasic();
    }

    /**
     * Manejo básico de subida por chunks sin la librería del core
     */
    private function handleChunkUploadBasic()
    {
        $chunkNumber = isset($_REQUEST['resumableChunkNumber']) ? (int) $_REQUEST['resumableChunkNumber'] : 0;
        $totalChunks = isset($_REQUEST['resumableTotalChunks']) ? (int) $_REQUEST['resumableTotalChunks'] : 0;
        $filename = isset($_REQUEST['resumableFilename']) ? basename($_REQUEST['resumableFilename']) : '';
        $identifier = isset($_REQUEST['resumableIdentifier']) ? preg_replace('/[^a-zA-Z0-9_-]/', '', $_REQUEST['resumableIdentifier']) : '';

        if (empty($filename) || empty($identifier)) {
            http_response_code(400);
            echo json_encode(['message' => 'Parámetros inválidos']);
            exit;
        }

        // Validar extensión
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext !== 'zip') {
            http_response_code(400);
            echo json_encode(['message' => 'Solo se permiten archivos .zip']);
            exit;
        }

        $tempDir = sys_get_temp_dir() . '/resumable_' . $identifier;
        $chunkFile = $tempDir . '/chunk_' . str_pad($chunkNumber, 4, '0', STR_PAD_LEFT);

        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            // Test si el chunk ya existe
            if (file_exists($chunkFile)) {
                http_response_code(200);
            } else {
                http_response_code(204);
            }
            exit;
        }

        // POST: recibir chunk
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }

        if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
            move_uploaded_file($_FILES['file']['tmp_name'], $chunkFile);
        }

        // Comprobar si todos los chunks han llegado
        $allChunksPresent = true;
        for ($i = 1; $i <= $totalChunks; $i++) {
            if (!file_exists($tempDir . '/chunk_' . str_pad($i, 4, '0', STR_PAD_LEFT))) {
                $allChunksPresent = false;
                break;
            }
        }

        if ($allChunksPresent) {
            // Ensamblar el archivo final
            $finalPath = $this->backup_manager->get_backup_path() . DIRECTORY_SEPARATOR . $filename;
            $fp = fopen($finalPath, 'wb');

            if ($fp) {
                for ($i = 1; $i <= $totalChunks; $i++) {
                    $chunkPath = $tempDir . '/chunk_' . str_pad($i, 4, '0', STR_PAD_LEFT);
                    $chunkContent = file_get_contents($chunkPath);
                    fwrite($fp, $chunkContent);
                    @unlink($chunkPath);
                }
                fclose($fp);
                @rmdir($tempDir);

                echo json_encode(['message' => 'Archivo subido correctamente']);
            } else {
                http_response_code(500);
                echo json_encode(['message' => 'Error al ensamblar el archivo']);
            }
        }

        exit;
    }

    /**
     * Elimina un directorio de forma recursiva
     * 
     * @param string $dir
     * @return bool
     */
    private function deleteDirectoryRecursive($dir)
    {
        if (!is_dir($dir)) {
            return true;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->deleteDirectoryRecursive($path) : @unlink($path);
        }

        return @rmdir($dir);
    }

    /**
     * Obtiene la ruta del directorio de backups
     * 
     * @return string
     */
    public function getBackupPath()
    {
        if ($this->backup_manager === null) {
            require_once __DIR__ . '/../lib/backup_manager.php';
            $this->backup_manager = new backup_manager();
        }

        return $this->backup_manager->get_backup_path();
    }

    /**
     * Valida CSRF en peticiones AJAX (GET/POST) antes de ejecutar trabajo costoso.
     */
    private function requireAjaxCsrf(): void
    {
        $token = trim((string) ($this->getQueryParam('_csrf_token') ?: $this->getPostParam('_csrf_token', '')));
        if ($token === '' || !\FSFramework\Security\CsrfManager::isValid($token)) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'success' => false,
                'message' => 'Token de seguridad inválido. Recarga la página.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * Obtiene un parámetro GET de forma compatible con versiones anteriores del framework.
     * Usa $this->request (Symfony) si está disponible, sino $_GET.
     * 
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    private function getQueryParam($name, $default = null)
    {
        if (isset($this->request) && $this->request !== null) {
            return $this->request->query->get($name, $default);
        }
        return isset($_GET[$name]) ? $_GET[$name] : $default;
    }

    /**
     * Obtiene un parámetro POST de forma compatible con versiones anteriores del framework.
     * Usa $this->request (Symfony) si está disponible, sino $_POST.
     * 
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    private function getPostParam($name, $default = null)
    {
        if (isset($this->request) && $this->request !== null) {
            return $this->request->request->get($name, $default);
        }
        return isset($_POST[$name]) ? $_POST[$name] : $default;
    }
}
