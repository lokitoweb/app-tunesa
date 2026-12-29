<?php

namespace App\Modules\Core\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Marca blanca extendida + configuración de la app móvil, una fila por empresa.
 *
 * La fila con tenant_id NULL es el valor por defecto de la plataforma (lo
 * edita el Super Admin en la vista global). No usa BelongsToTenant: la fila
 * global no tiene empresa y el scope automático la ocultaría o le pondría el
 * tenant_id de la request; las consultas filtran tenant_id de forma explícita.
 *
 * Valores efectivos: TenantSetting::forTenant($tenant) devuelve una instancia
 * en memoria (no se guarda) con fila de la empresa > fila global > DEFAULTS.
 */
class TenantSetting extends Model
{
    /** Valores de fábrica si ni la empresa ni la plataforma definieron nada */
    public const DEFAULTS = [
        'trade_name'              => null,   // defaults(): APP_NAME de la instalación
        'primary_color'           => '#3C729E',
        'secondary_color'         => '#F59E0B',
        'accent_color'            => '#10B981',
        'navbar_color'            => '#0F172A',
        'api_base_url'            => null,
        'min_supported_version'   => '1.0.0',
        'latest_version'          => null,
        'force_update'            => false,
        'update_url'              => null,
        // Horas tras publicarse en que una versión de Android pasa a ser obligatoria sola (-1 = nunca, 0 = al instante)
        'update_deadline_hours'   => -1,
        'selfie_required'         => true,
        'face_detection_required' => false,
        'offline_mode_enabled'    => false,
        'offline_max_hours'       => 24,
        'max_gps_accuracy_meters' => 100,
        'default_grace_minutes'   => 10,
        'lunch_minutes'           => 45,
        // Regla vigente 9 (QA Ronda 2): días de vacaciones por año de servicio, régimen general
        'vacation_days_per_year'  => 30,
        // Liquidación: remuneración mínima vital y asignación familiar (% de la RMV); valores de Perú, editables
        'minimum_wage'            => 1130,
        'family_allowance_pct'    => 10,
        'lunch_paid'              => false,
        // Solo se marca entrada un día con turno programado (o autorizado por RRHH)
        'punch_requires_schedule' => true,
        // No se marca antes de hora: entrada desde 1 min antes, fin de refrigerio 1 min antes de completarlo, salida exacta
        'punch_time_limits'       => true,
        'clock_in_early_minutes'  => 1,
        'break_end_early_minutes' => 1,
        'clock_out_early_minutes' => 0,
        // Choferes (cargo con «Control por viajes»): días de trabajo y de descanso al mes
        'trip_work_days'          => 26,
        'trip_rest_days'          => 4,
        'default_geofence_radius' => 50,
        'mock_location_policy'    => 'reject',
        'max_time_drift_seconds'  => 300,
        // Recordatorios push: 5 minutos después de la hora de entrada y de la de salida del turno
        'entry_reminder_minutes'  => 5,
        'entry_reminder_timing'   => 'after',
        'exit_reminder_minutes'   => 5,
        'exit_reminder_timing'    => 'after',
        'geocoding_provider'      => 'nominatim',
        // Encendido por defecto: solo envía si la plataforma cargó la cuenta de
        // servicio de Firebase (fcmEnabled()). Una empresa puede apagarlo.
        'fcm_enabled'             => true,
        // El colaborador puede cambiar su contraseña desde la app (Mi perfil)
        'self_password_change'    => true,
        // Correo de acceso de los colaboradores: [DNI]@dominio
        'login_email_domain'      => null,   // defaults(): LOGIN_EMAIL_DOMAIN o el dominio de la instalación
        // Fondo del login: segundos de cada imagen
        'login_slide_seconds'     => 8,
        // Quién desarrolló el sistema («Powered by …»)
        'credit_label'            => 'Powered by',
        'credit_name'             => 'ESOLUTIONSNET',
        'credit_on_login'         => true,
        'credit_on_panel'         => true,
    ];

    /** Crédito del desarrollador: solo lo cambia el Super Admin y vale para toda la plataforma */
    public const CREDIT_FIELDS = ['credit_label', 'credit_name', 'credit_url', 'credit_on_login', 'credit_on_panel'];

    /**
     * Fondos del login si nadie cargó los suyos. Fotos de Unsplash (licencia libre, uso
     * comercial sin atribución): QVVHV24DA_o, URcajvag5PY, pt0nGH-NvoA, fllxjm9v_eE.
     */
    public const DEFAULT_LOGIN_BACKGROUNDS = [
        'img/antigravity-bg.jpg', 'img/login/oficina-2.webp', 'img/login/oficina-3.webp', 'img/login/oficina-4.webp', 'img/login/oficina-5.webp',
    ];

    /** Máximo de fondos del login por plataforma o empresa */
    public const MAX_LOGIN_BACKGROUNDS = 8;

    public const MOCK_LOCATION_POLICIES = ['reject', 'flag'];

    public const GEOCODING_PROVIDERS = ['nominatim', 'google'];

    /** Recordatorios de entrada y salida: antes o después de la hora del turno */
    public const REMINDER_TIMINGS = ['before', 'after'];

    /** Plazos para que una versión nueva de la app pase a ser obligatoria (horas; -1 = nunca) */
    public const UPDATE_DEADLINES = [-1 => 'No, solo avisar', 0 => 'Sí, apenas se publica', 12 => 'Sí, a las 12 horas', 24 => 'Sí, a las 24 horas', 48 => 'Sí, a los 2 días', 72 => 'Sí, a los 3 días', 168 => 'Sí, a los 7 días'];

    /**
     * De dónde salió la app instalada (cabecera X-App-Channel). Solo la que se instala con el APK sigue las
     * versiones de este servidor; las de tienda se actualizan cuando la tienda aprueba la suya.
     */
    public const STORE_CHANNELS = ['play', 'ios'];

    /** Columnas de configuración editables (NULL = heredar) */
    public const SETTING_FIELDS = [
        'trade_name', 'contact_email', 'contact_phone', 'website', 'address', 'login_email_domain', 'login_slide_seconds',
        'accent_color', 'navbar_color',
        'api_base_url', 'min_supported_version', 'latest_version', 'force_update', 'update_url', 'update_deadline_hours', 'update_notes',
        'selfie_required', 'face_detection_required', 'offline_mode_enabled', 'offline_max_hours', 'max_gps_accuracy_meters',
        'default_grace_minutes', 'lunch_minutes', 'lunch_paid', 'vacation_days_per_year', 'punch_requires_schedule', 'default_geofence_radius',
        'punch_time_limits', 'clock_in_early_minutes', 'break_end_early_minutes', 'clock_out_early_minutes', 'trip_work_days', 'trip_rest_days',
        'entry_reminder_minutes', 'entry_reminder_timing', 'exit_reminder_minutes', 'exit_reminder_timing',
        'privacy_policy', 'privacy_policy_updated_on',
        'webhook_url', 'notification_endpoint',
        'mock_location_policy', 'max_time_drift_seconds', 'geocoding_provider', 'fcm_enabled', 'self_password_change',
        // Servicios externos (solo SuperAdmin, ver SERVICE_FIELDS); los secretos van en SECRET_FIELDS
        'migo_ruc_url', 'migo_dni_url', 'nubefact_url',
        'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'mail_from_address', 'mail_from_name',
        // Alertas de vencimientos (propias de cada empresa)
        'expiry_alert_emails', 'expiry_alert_telegram_chats', 'expiry_alert_days',
        'minimum_wage', 'family_allowance_pct',
        ...self::CREDIT_FIELDS,
    ];

    /** Credenciales de servicios externos: las administra solo el SuperAdmin (plataforma o empresa) */
    public const SERVICE_FIELDS = [
        'migo_api_token', 'migo_ruc_url', 'migo_dni_url', 'nubefact_url', 'nubefact_token',
        'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'mail_from_address', 'mail_from_name', 'telegram_bot_token',
    ];

    /** Imágenes guardadas en esta tabla (el logo claro de una empresa vive en tenants.logo_path) */
    public const IMAGE_FIELDS = ['logo' => 'logo_path', 'logo_dark' => 'logo_dark_path', 'favicon' => 'favicon_path', 'splash' => 'splash_path'];

    /**
     * Secretos cifrados. maps_api_key es la clave de Google Maps (en formularios
     * y API se llama google_maps_api_key); fcm_service_account_json es la cuenta
     * de servicio de Firebase (solo fila global).
     */
    public const SECRET_FIELDS = ['webhook_secret', 'maps_api_key', 'fcm_service_account_json', 'migo_api_token', 'nubefact_token', 'smtp_password', 'telegram_bot_token'];

    /** Solo valen en la fila global: una empresa usa sus columnas de `tenants` */
    public const PLATFORM_ONLY = ['logo_path', 'primary_color', 'secondary_color', 'fcm_service_account_json', ...self::CREDIT_FIELDS];

    /** Propios de cada empresa: no se heredan de la plataforma */
    public const NOT_INHERITED = ['trade_name', 'webhook_url', 'webhook_secret', 'notification_endpoint', 'expiry_alert_emails', 'expiry_alert_telegram_chats'];

    private const META_COLUMNS = ['id', 'tenant_id', 'updated_by', 'created_at', 'updated_at'];

    protected $table = 'tenant_settings';

    protected $fillable = [
        'tenant_id', 'updated_by',
        'trade_name', 'logo_path', 'logo_dark_path', 'favicon_path', 'splash_path', 'login_backgrounds', 'login_slide_seconds',
        'contact_email', 'contact_phone', 'website', 'address', 'login_email_domain',
        'primary_color', 'secondary_color', 'accent_color', 'navbar_color',
        'api_base_url', 'min_supported_version', 'latest_version', 'force_update', 'update_url', 'update_deadline_hours', 'update_notes',
        'selfie_required', 'face_detection_required', 'offline_mode_enabled', 'offline_max_hours', 'max_gps_accuracy_meters',
        'default_grace_minutes', 'lunch_minutes', 'lunch_paid', 'vacation_days_per_year', 'punch_requires_schedule', 'default_geofence_radius',
        'punch_time_limits', 'clock_in_early_minutes', 'break_end_early_minutes', 'clock_out_early_minutes', 'trip_work_days', 'trip_rest_days',
        'entry_reminder_minutes', 'entry_reminder_timing', 'exit_reminder_minutes', 'exit_reminder_timing',
        'privacy_policy', 'privacy_policy_updated_on',
        'webhook_url', 'webhook_secret', 'maps_api_key', 'notification_endpoint',
        'mock_location_policy', 'max_time_drift_seconds', 'geocoding_provider', 'fcm_service_account_json', 'fcm_enabled', 'self_password_change',
        'migo_api_token', 'migo_ruc_url', 'migo_dni_url', 'nubefact_url', 'nubefact_token',
        'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'mail_from_address', 'mail_from_name',
        'telegram_bot_token', 'expiry_alert_emails', 'expiry_alert_telegram_chats', 'expiry_alert_days',
        'minimum_wage', 'family_allowance_pct',
        ...self::CREDIT_FIELDS,
    ];

    protected $hidden = ['webhook_secret', 'maps_api_key', 'fcm_service_account_json', 'migo_api_token', 'nubefact_token', 'smtp_password', 'telegram_bot_token'];

    protected $casts = [
        'force_update'            => 'boolean',
        'update_deadline_hours'   => 'integer',
        'selfie_required'         => 'boolean',
        'face_detection_required' => 'boolean',
        'offline_mode_enabled'    => 'boolean',
        'lunch_paid'              => 'boolean',
        'punch_requires_schedule' => 'boolean',
        'punch_time_limits'       => 'boolean',
        'clock_in_early_minutes'  => 'integer',
        'break_end_early_minutes' => 'integer',
        'clock_out_early_minutes' => 'integer',
        'trip_work_days'          => 'integer',
        'trip_rest_days'          => 'integer',
        'offline_max_hours'       => 'integer',
        'max_gps_accuracy_meters' => 'integer',
        'default_grace_minutes'   => 'integer',
        'lunch_minutes'           => 'integer',
        'vacation_days_per_year'  => 'integer',
        'minimum_wage'            => 'float',
        'family_allowance_pct'    => 'float',
        'default_geofence_radius' => 'integer',
        'webhook_secret'          => 'encrypted',
        'maps_api_key'            => 'encrypted',
        'fcm_service_account_json' => 'encrypted',
        'migo_api_token'          => 'encrypted',
        'nubefact_token'          => 'encrypted',
        'smtp_password'           => 'encrypted',
        'telegram_bot_token'      => 'encrypted',
        'smtp_port'               => 'integer',
        'fcm_enabled'             => 'boolean',
        'self_password_change'    => 'boolean',
        'max_time_drift_seconds'  => 'integer',
        'entry_reminder_minutes'  => 'integer',
        'exit_reminder_minutes'   => 'integer',
        'login_backgrounds'       => 'array',
        'login_slide_seconds'     => 'integer',
        'credit_on_login'         => 'boolean',
        'credit_on_panel'         => 'boolean',
    ];

    /** Monto de la asignación familiar: % de la remuneración mínima (Regímenes laborales) */
    public function familyAllowance(): float
    {
        return round((float) $this->minimum_wage * (float) $this->family_allowance_pct / 100, 2);
    }

    /** Instancia resuelta por forTenant(): solo lectura */
    public bool $isEffective = false;

    public ?Tenant $resolvedTenant = null;

    public ?TenantSetting $tenantRow = null;

    public ?TenantSetting $globalRow = null;

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    // =========================================================================
    // FILAS (consultas explícitas por tenant_id)
    // =========================================================================

    public function scopeOfTenant(Builder $query, ?int $tenantId): Builder
    {
        return $tenantId === null ? $query->whereNull('tenant_id') : $query->where('tenant_id', $tenantId);
    }

    /** Fila guardada de la empresa (null = la plataforma), si existe */
    public static function rowFor(?Tenant $tenant): ?self
    {
        // orderBy: si alguna vez quedaran dos filas globales, siempre se lee la misma
        return static::query()->ofTenant($tenant?->id)->orderBy('id')->first();
    }

    /**
     * Fila global de la plataforma (tenant_id NULL), creándola si no existe.
     *
     * El índice único de tenant_id no impide varias filas NULL, así que la
     * creación va en una transacción con bloqueo: es el único camino de
     * código que crea la fila global.
     */
    public static function platform(): self
    {
        return DB::transaction(function () {
            $row = static::query()->whereNull('tenant_id')->orderBy('id')->lockForUpdate()->first();

            if (! $row) {
                $row = new static();
                $row->tenant_id = null;
                $row->save();
            }

            return $row;
        });
    }

    /** Prefijo de los secretos de webhook generados por la plataforma */
    public const WEBHOOK_SECRET_PREFIX = 'whsec_';

    /** Secreto nuevo y aleatorio para firmar los webhooks (HMAC-SHA256) */
    public static function generateWebhookSecret(): string
    {
        return self::WEBHOOK_SECRET_PREFIX . Str::random(32);
    }

    /**
     * Secreto del webhook en claro; null si no hay o no se puede descifrar
     * (APP_KEY cambiada: se trata como vacío y se genera otro).
     */
    public function readableWebhookSecret(): ?string
    {
        try {
            return filled($this->webhook_secret) ? $this->webhook_secret : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Fila de la empresa (o de la plataforma) con secreto de webhook garantizado:
     * si está vacío se genera y se guarda. Las integraciones nunca quedan sin firma.
     */
    public static function ensureWebhookSecret(?Tenant $tenant): self
    {
        return DB::transaction(function () use ($tenant) {
            $row = static::editableRowFor($tenant);

            if ($row->readableWebhookSecret() === null) {
                $row->webhook_secret = static::generateWebhookSecret();
                $row->save();
            }

            return $row;
        });
    }

    /** Cambia el secreto por uno nuevo y lo devuelve */
    public static function regenerateWebhookSecret(?Tenant $tenant): string
    {
        return DB::transaction(function () use ($tenant) {
            $row = static::editableRowFor($tenant);
            $row->webhook_secret = $secret = static::generateWebhookSecret();
            $row->save();

            return $secret;
        });
    }

    /** Fila a editar: la existente o una nueva con el tenant_id correcto */
    public static function editableRowFor(?Tenant $tenant): self
    {
        if (! $tenant) {
            return static::platform();
        }

        $row = static::rowFor($tenant) ?? new static();
        $row->tenant_id = $tenant->id;

        return $row;
    }

    /**
     * Configuración efectiva: fila de la empresa sobre la fila global sobre
     * los valores de fábrica. Sin empresa = valores de la plataforma.
     */
    /**
     * Como forTenant(), pero nunca falla: las páginas de error se dibujan aunque
     * la base de datos no responda (caída, migraciones pendientes). Sin base de
     * datos devuelve la marca por defecto.
     */
    /** DEFAULTS con los respaldos del servidor (.env): nombre y dominio de acceso propios de la instalación */
    public static function defaults(): array
    {
        $defaults = self::DEFAULTS;
        $defaults['punch_requires_schedule'] = (bool) config('attendance.punch_requires_schedule', true);
        $defaults['trade_name'] = (string) config('app.name');
        $defaults['login_email_domain'] = strtolower(ltrim((string) (config('app.login_email_domain') ?: config('app.domain')), '@'));

        return $defaults;
    }

    public static function forTenantOrDefaults(?Tenant $tenant): self
    {
        try {
            return static::forTenant($tenant);
        } catch (\Throwable) {
            $effective = new static();
            $effective->setRawAttributes(['tenant_id' => null] + self::defaults(), true);
            $effective->exists      = false;
            $effective->isEffective = true;

            return $effective;
        }
    }

    public static function forTenant(?Tenant $tenant): self
    {
        $global    = static::rowFor(null);
        $tenantRow = $tenant ? static::rowFor($tenant) : null;

        $values = self::defaults();
        foreach (self::overrides($global) as $key => $value) {
            $values[$key] = $value;
        }

        if ($tenant) {
            foreach (self::NOT_INHERITED as $key) {
                $values[$key] = null;
            }
            foreach (self::overrides($tenantRow) as $key => $value) {
                if (! in_array($key, self::PLATFORM_ONLY, true)) {
                    $values[$key] = $value;
                }
            }
        }

        $effective = new static();
        $effective->setRawAttributes(['tenant_id' => $tenant?->id] + $values, true);
        $effective->exists         = false;
        $effective->isEffective    = true;
        $effective->resolvedTenant = $tenant;
        $effective->tenantRow      = $tenantRow;
        $effective->globalRow      = $global;

        return $effective;
    }

    /** Columnas no nulas de una fila (valores crudos: los secretos siguen cifrados) */
    private static function overrides(?self $row): array
    {
        if (! $row) {
            return [];
        }

        return array_filter(
            array_diff_key($row->getAttributes(), array_flip(self::META_COLUMNS)),
            fn ($v) => $v !== null && $v !== '',
        );
    }

    public function save(array $options = []): bool
    {
        if ($this->isEffective) {
            throw new LogicException('La configuración efectiva es de solo lectura; edita la fila con editableRowFor().');
        }

        return parent::save($options);
    }

    // =========================================================================
    // VALORES EFECTIVOS
    // =========================================================================

    /** Dominio del correo de acceso [DNI]@dominio (en minúsculas, sin @) */
    public function loginEmailDomain(): string
    {
        return strtolower(ltrim(trim((string) ($this->login_email_domain ?: self::defaults()['login_email_domain'])), '@'));
    }

    public function tradeName(): string
    {
        return $this->trade_name ?: ($this->resolvedTenant?->company_name ?: self::defaults()['trade_name']);
    }

    // ------------------------------------------------------------------ servicios externos
    // Valor efectivo: el de la empresa, si no el de la plataforma (panel SuperAdmin), si no .env.

    /** Migo (RUC/DNI): ['token' => ..., 'ruc_url' => ..., 'dni_url' => ...] */
    public function migo(): array
    {
        return [
            'token'   => $this->secretOr('migo_api_token', config('services.migo.token')),
            'ruc_url' => $this->migo_ruc_url ?: config('services.migo.ruc_url'),
            'dni_url' => $this->migo_dni_url ?: config('services.migo.dni_url'),
        ];
    }

    /** Nubefact: ['url' => ..., 'token' => ..., 'demo' => bool] */
    public function nubefact(): array
    {
        $url = $this->nubefact_url ?: config('services.nubefact.url');

        return ['url' => $url, 'token' => $this->secretOr('nubefact_token', config('services.nubefact.token')), 'demo' => str_contains((string) $url, 'demo.')];
    }

    /** SMTP propio (empresa o plataforma), o null para usar el mailer por defecto del .env */
    public function smtp(): ?array
    {
        if (blank($this->smtp_host)) {
            return null;
        }

        return [
            'transport'  => 'smtp',
            'host'       => $this->smtp_host,
            'port'       => $this->smtp_port ?: 587,
            'encryption' => $this->smtp_encryption ?: 'tls',
            'username'   => $this->smtp_username,
            'password'   => $this->secretOr('smtp_password', null),
            'from'       => ['address' => $this->mail_from_address ?: config('mail.from.address'), 'name' => $this->mail_from_name ?: $this->tradeName()],
        ];
    }

    /**
     * Alertas de vencimientos: a quién (correos y chats de Telegram de la empresa) y cuántos días
     * antes. Token de Telegram: el de la empresa, si no el de la plataforma, si no el .env.
     *
     * @return array{emails: list<string>, chats: list<string>, days: list<int>, telegram_token: ?string}
     */
    public function expiryAlerts(): array
    {
        $list = fn (?string $v) => array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $v)), fn ($x) => $x !== ''));
        $days = array_values(array_unique(array_map('intval', array_filter($list($this->expiry_alert_days ?: '30,15,7,1,0'), 'is_numeric'))));
        rsort($days);

        return [
            'emails'         => array_values(array_filter($list($this->expiry_alert_emails), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))),
            'chats'          => array_values(array_filter($list($this->expiry_alert_telegram_chats), fn ($c) => preg_match('/^-?\d{3,20}$|^@\w{5,32}$/', $c))),
            'days'           => $days,
            'telegram_token' => $this->secretOr('telegram_bot_token', config('services.telegram.bot_token')),
        ];
    }

    /** Secreto descifrado; si no se puede descifrar (APP_KEY cambiada) o está vacío, el respaldo */
    private function secretOr(string $field, ?string $fallback): ?string
    {
        try {
            return $this->{$field} ?: $fallback;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    public function primaryColor(): string
    {
        return self::hexOr($this->resolvedTenant?->primary_color, self::hexOr($this->primary_color, self::DEFAULTS['primary_color']));
    }

    public function secondaryColor(): string
    {
        return self::hexOr($this->resolvedTenant?->secondary_color, self::hexOr($this->secondary_color, self::DEFAULTS['secondary_color']));
    }

    public function accentColor(): string
    {
        return self::hexOr($this->accent_color, self::DEFAULTS['accent_color']);
    }

    public function navbarColor(): string
    {
        return self::hexOr($this->navbar_color, self::DEFAULTS['navbar_color']);
    }

    /** true si la empresa o la plataforma eligió un color de barra (el panel solo lo aplica entonces) */
    public function hasCustomNavbar(): bool
    {
        // La instancia efectiva siempre trae el color de fábrica: se miran las filas guardadas
        return $this->isEffective
            ? self::isHex($this->tenantRow?->navbar_color) || self::isHex($this->globalRow?->navbar_color)
            : self::isHex($this->navbar_color);
    }

    /** Logo claro: el de la empresa (tenants.logo_path) o el de la plataforma */
    public function logoPath(): ?string
    {
        return $this->resolvedTenant?->logo_path ?: $this->logo_path;
    }

    /**
     * Logo para fondo oscuro. Si la empresa tiene logo propio pero no versión
     * oscura se usa su logo claro (nunca el de la plataforma junto a su marca).
     */
    public function logoDarkPath(): ?string
    {
        if ($this->resolvedTenant?->logo_path && ! $this->tenantRow?->logo_dark_path) {
            return $this->resolvedTenant->logo_path;
        }

        return $this->logo_dark_path ?: $this->logoPath();
    }

    public function logoUrl(): ?string
    {
        return self::publicUrl($this->logoPath());
    }

    /** Logo incluido con la plataforma: se usa mientras nadie suba el suyo en "Marca y app" */
    public const DEFAULT_LOGO = 'img/logo-default.png';

    /** Versión para fondo oscuro del logo por defecto */
    public const DEFAULT_LOGO_DARK = 'img/logo-default-white.png';

    /** Logo a pintar en el panel: el subido (empresa o plataforma) o el de la plataforma por defecto */
    public function displayLogoUrl(): string
    {
        return $this->logoUrl() ?? asset(self::DEFAULT_LOGO);
    }

    /** ¿Se está mostrando el logo por defecto? (en tema oscuro va sobre una pastilla clara) */
    public function usesDefaultLogo(): bool
    {
        return $this->logoUrl() === null;
    }

    public function logoDarkUrl(): ?string
    {
        return self::publicUrl($this->logoDarkPath());
    }

    public function faviconUrl(): ?string
    {
        return self::publicUrl($this->favicon_path);
    }

    public function splashUrl(): ?string
    {
        return self::publicUrl($this->splash_path);
    }

    /** Fondos del login en orden: los de la empresa, si no los de la plataforma, si no los incluidos */
    public function loginBackgroundUrls(): array
    {
        $paths = array_values(array_filter((array) $this->login_backgrounds));

        return $paths
            ? array_map(fn (string $p) => self::publicUrl($p), $paths)
            : array_map(fn (string $p) => asset($p), self::DEFAULT_LOGIN_BACKGROUNDS);
    }

    /**
     * «Powered by …» para un lugar ('login' o 'panel'); null si ahí está oculto. El enlace se lee de la fila de la
     * plataforma: sin página, el nombre sale sin enlace.
     *
     * @return array{label: ?string, name: string, url: ?string}|null
     */
    public function credit(string $where): ?array
    {
        return $this->{"credit_on_{$where}"} ? [
            'label' => $this->credit_label, 'name' => $this->credit_name, 'url' => $this->globalRow?->credit_url,
        ] : null;
    }

    /** Segundos que se muestra cada fondo del login (4 a 30) */
    public function loginSlideSeconds(): int
    {
        return max(4, min(30, (int) ($this->login_slide_seconds ?: self::DEFAULTS['login_slide_seconds'])));
    }

    /**
     * Precisión GPS máxima: la de la empresa o la plataforma si la definieron;
     * si no, ATTENDANCE_MAX_GPS_ACCURACY (config/attendance.php).
     */
    public function maxGpsAccuracy(): int
    {
        $explicit = ($this->resolvedTenant ? $this->tenantRow?->max_gps_accuracy_meters : null)
            ?? $this->globalRow?->max_gps_accuracy_meters;

        return (int) ($explicit ?? config('attendance.max_gps_accuracy_meters', self::DEFAULTS['max_gps_accuracy_meters']));
    }

    /**
     * GPS simulado: "reject" (422 MOCK_LOCATION_DETECTED) o "flag" (se acepta
     * como sospechosa con motivo MOCK_LOCATION). Empresa → plataforma →
     * ATTENDANCE_REJECT_MOCK_LOCATION de .env (true = reject, false = flag).
     */
    public function mockLocationPolicy(): string
    {
        $explicit = ($this->resolvedTenant ? $this->tenantRow?->mock_location_policy : null)
            ?? $this->globalRow?->mock_location_policy;

        if (in_array($explicit, self::MOCK_LOCATION_POLICIES, true)) {
            return $explicit;
        }

        return config('attendance.reject_mock_location', true) ? 'reject' : 'flag';
    }

    /** Diferencia máxima (s) entre el reloj del teléfono y el del servidor antes de marcar TIME_DRIFT */
    public function maxTimeDriftSeconds(): int
    {
        return max(0, (int) ($this->max_time_drift_seconds ?? self::DEFAULTS['max_time_drift_seconds']));
    }

    /**
     * Minutos respecto a la hora de entrada ($kind 'entry') o de salida ('exit') en que sale el
     * recordatorio push: negativo = antes (-5 = 5 minutos antes), positivo = después, 0 = a la hora exacta.
     */
    public function reminderOffsetMinutes(string $kind = 'entry'): int
    {
        $minutes = max(0, min(120, (int) ($this->{"{$kind}_reminder_minutes"} ?? self::DEFAULTS["{$kind}_reminder_minutes"])));
        $timing  = $this->{"{$kind}_reminder_timing"};
        $timing  = in_array($timing, self::REMINDER_TIMINGS, true) ? $timing : self::DEFAULTS["{$kind}_reminder_timing"];

        return $timing === 'before' ? -$minutes : $minutes;
    }

    /** Clave de Google Maps (columna maps_api_key, cifrada). Se hereda de la plataforma. */
    public function googleMapsApiKey(): ?string
    {
        return filled($this->maps_api_key) ? (string) $this->maps_api_key : null;
    }

    /** Proveedor elegido en Marca y app (nominatim | google) */
    public function configuredGeocodingProvider(): string
    {
        return in_array($this->geocoding_provider, self::GEOCODING_PROVIDERS, true)
            ? $this->geocoding_provider
            : self::DEFAULTS['geocoding_provider'];
    }

    /** Proveedor que realmente se usa: Google solo si está elegido y hay clave; si no, Nominatim */
    public function geocodingProvider(): string
    {
        return $this->configuredGeocodingProvider() === 'google' && $this->googleMapsApiKey() ? 'google' : 'nominatim';
    }

    /**
     * Cuenta de servicio de Firebase (fila global). null si no hay o si el JSON
     * no trae lo necesario para FCM HTTP v1.
     *
     * @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    public function fcmServiceAccount(): ?array
    {
        return self::parseServiceAccount($this->globalRow?->fcm_service_account_json);
    }

    /** Valida y normaliza el JSON de una cuenta de servicio de Google */
    public static function parseServiceAccount(?string $json): ?array
    {
        if (blank($json)) {
            return null;
        }

        $data = json_decode($json, true);
        if (! is_array($data) || blank($data['project_id'] ?? null) || blank($data['client_email'] ?? null)
            || ! is_string($data['private_key'] ?? null) || ! str_contains($data['private_key'], 'PRIVATE KEY')) {
            return null;
        }

        return [
            'project_id'   => (string) $data['project_id'],
            'client_email' => (string) $data['client_email'],
            'private_key'  => $data['private_key'],
            // Siempre el de Google: el JSON subido no decide a qué URL se envía la firma (SSRF)
            'token_uri'    => \App\Modules\Integrations\Services\Push\FcmSender::TOKEN_URI,
        ];
    }

    /** Push activo: fcm_enabled efectivo (empresa → plataforma) y credenciales válidas en la plataforma */
    public function fcmEnabled(): bool
    {
        return (bool) $this->fcm_enabled && $this->fcmServiceAccount() !== null;
    }

    /** "Rechazar" = modo estricto; se guarda en company_configurations.geofence_policy */
    public function geofenceStrictMode(): bool
    {
        if (! $this->resolvedTenant) {
            return true;
        }

        return ! CompanyConfiguration::forTenantId($this->resolvedTenant->id)->flagsOutOfGeofence();
    }

    public function contact(): array
    {
        // El contacto de una empresa es suyo (fila propia o datos de `tenants`),
        // nunca el soporte de la plataforma.
        $tenant = $this->resolvedTenant;
        $row    = $tenant ? $this->tenantRow : $this->globalRow;

        return [
            'email'   => ($row?->contact_email ?: $tenant?->email) ?: null,
            'phone'   => ($row?->contact_phone ?: $tenant?->phone) ?: null,
            'website' => $row?->website ?: null,
            'address' => ($row?->address ?: $tenant?->address) ?: null,
        ];
    }

    public function branding(): array
    {
        return [
            'logo_url'        => $this->logoUrl(),
            'logo_dark_url'   => $this->logoDarkUrl(),
            'favicon_url'     => $this->faviconUrl(),
            'splash_url'      => $this->splashUrl(),
            'primary_color'   => $this->primaryColor(),
            'secondary_color' => $this->secondaryColor(),
            'accent_color'    => $this->accentColor(),
            // null si nadie eligió color de barra: la app usa su barra clara (igual que el panel)
            'navbar_color'    => $this->hasCustomNavbar() ? $this->navbarColor() : null,
        ];
    }

    /**
     * ¿Esta persona debe tomarse selfie en la entrada y la salida? La empresa la exige
     * (selfie_required) salvo a los roles con «Marcar entrada y salida sin selfie» (Roles y permisos).
     */
    public function selfieRequiredFor(?\App\Modules\Core\Models\User $user): bool
    {
        return (bool) $this->selfie_required && ! $user?->hasPermission('attendance.mark_without_selfie');
    }

    /** @param ?string $channel de dónde salió la app (STORE_CHANNELS); null = instalada con el APK */
    public function mobile(?string $channel = null): array
    {
        $store   = in_array($channel, self::STORE_CHANNELS, true);
        $release = $store ? null : AppRelease::latestRelease();
        $minimum = $this->requiredVersion($channel);

        return [
            // Un túnel viejo guardado se reemplaza por APP_URL (ver PlatformUrl)
            'api_base_url'            => \App\Modules\Core\Support\PlatformUrl::apiBaseUrl($this->api_base_url),
            'min_supported_version'   => $minimum ?? ($this->min_supported_version ?: self::DEFAULTS['min_supported_version']),
            // La de la tienda la anuncia la propia tienda: puede tardar días en aprobar la que ya salió en APK
            'latest_version'          => $store ? null : ($this->latest_version ?: null),
            'force_update'            => $minimum !== null,
            // Sin enlace propio: el de descarga de este servidor (las apps anteriores a la actualización integrada lo abren)
            'update_url'              => $this->update_url ?: ($release ? route('app.download') : null),
            'update_notes'            => $this->update_notes ?: null,
            // Descarga e instalación dentro de la app (solo Android instalado con el APK)
            'android_update'          => $release?->toApi(),
            'selfie_required'         => (bool) $this->selfie_required,
            'face_detection_required' => (bool) $this->face_detection_required,
            'offline_mode_enabled'    => (bool) $this->offline_mode_enabled,
            'offline_max_hours'       => (int) $this->offline_max_hours,
            'max_gps_accuracy_meters' => $this->maxGpsAccuracy(),
            'geofence_strict_mode'    => $this->geofenceStrictMode(),
            'mock_location_policy'    => $this->mockLocationPolicy(),
            'max_time_drift_seconds'  => $this->maxTimeDriftSeconds(),
            'geocoding_provider'      => $this->geocodingProvider(),
            'fcm_enabled'             => $this->fcmEnabled(),
            'self_password_change'    => (bool) $this->self_password_change,
        ];
    }

    /**
     * Desde cuántos minutos antes de la hora del horario se puede marcar (null = sin límite).
     * La app los usa para avisar antes; el servidor los aplica en AttendanceService.
     *
     * @return array{clock_in: int, break_end: int, clock_out: int}|null
     */
    public function punchTimeLimits(): ?array
    {
        if (! $this->punch_time_limits) {
            return null;
        }
        $minutes = fn (string $key) => max(0, min(240, (int) $this->{$key}));

        return [
            'clock_in'  => $minutes('clock_in_early_minutes'),
            'break_end' => $minutes('break_end_early_minutes'),
            'clock_out' => $minutes('clock_out_early_minutes'),
        ];
    }

    public function rules(): array
    {
        return [
            'grace_minutes'           => (int) $this->default_grace_minutes,
            'lunch_minutes'           => (int) $this->lunch_minutes,
            'lunch_paid'              => (bool) $this->lunch_paid,
            'punch_requires_schedule' => (bool) $this->punch_requires_schedule,
            'default_geofence_radius' => (int) $this->default_geofence_radius,
        ];
    }

    /** Fecha del último cambio que afecta a la configuración (para que la app sepa si recargar) */
    public function configVersion(): string
    {
        $stamps = array_filter([
            $this->resolvedTenant?->updated_at,
            $this->tenantRow?->updated_at,
            $this->globalRow?->updated_at,
            $this->resolvedTenant ? CompanyConfiguration::forTenantId($this->resolvedTenant->id)->updated_at : null,
        ]);

        $latest = collect($stamps)->sortByDesc(fn (CarbonInterface $d) => $d->getTimestamp())->first();

        return ($latest ?? Carbon::createFromTimestampUTC(0))->copy()->utc()->toIso8601String();
    }

    /** Respuesta de GET /api/v1/app/config (sin secretos) */
    public function toAppConfig(?string $channel = null): array
    {
        $tenant  = $this->resolvedTenant;
        $modules = ($tenant ? CompanyConfiguration::forTenantId($tenant->id) : new CompanyConfiguration())->toApi()['modules'];

        return [
            'tenant'   => $tenant ? [
                'slug'         => $tenant->slug,
                'company_name' => $tenant->company_name,
                'trade_name'   => $this->tradeName(),
            ] : null,
            'platform_name' => $tenant ? static::forTenantOrDefaults(null)->tradeName() : $this->tradeName(),
            'branding' => $this->branding(),
            'mobile'   => $this->mobile($channel),
            'rules'    => $this->rules(),
            'contact'  => $this->contact(),
            'modules'  => $modules,
            // Páginas públicas que exigen Google Play y App Store (LegalController)
            'legal'    => [
                'privacy_policy_url'   => route('legal.privacy'),
                'account_deletion_url' => route('legal.account-deletion'),
            ],
        ];
    }

    // =========================================================================
    // VERSIONES DE LA APP
    // =========================================================================

    /** "v1.2.3+45" → "1.2.3" (sin prefijo ni número de build) */
    public static function normalizeVersion(string $version): string
    {
        return ltrim(explode('+', trim($version), 2)[0], 'vV');
    }

    /**
     * Versión mínima obligatoria, o null si nada obliga a actualizar. Es la mayor entre:
     *  - la mínima escrita a mano, con «Obligar a actualizar» encendido (vale para todas las apps);
     *  - la última publicada en este servidor cuyo plazo ya venció (solo Android instalado con el APK).
     */
    public function requiredVersion(?string $channel = null): ?string
    {
        $versions = [];
        if ($this->force_update) {
            $versions[] = $this->min_supported_version ?: self::DEFAULTS['min_supported_version'];
        }

        $hours = (int) ($this->update_deadline_hours ?? self::DEFAULTS['update_deadline_hours']);
        if ($hours >= 0 && ! in_array($channel, self::STORE_CHANNELS, true) && ($release = AppRelease::latestRelease($hours))) {
            $versions[] = $release->version;
        }
        usort($versions, fn (string $a, string $b) => version_compare(self::normalizeVersion($b), self::normalizeVersion($a)));

        return $versions[0] ?? null;
    }

    /** true si con esta versión la app debe actualizarse para seguir */
    public function mustUpdate(string $appVersion, ?string $channel = null): bool
    {
        $required = $this->requiredVersion($channel);

        return $required !== null && version_compare(self::normalizeVersion($appVersion), self::normalizeVersion($required), '<');
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    public static function isHex(?string $value): bool
    {
        return is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1;
    }

    public static function hexOr(?string $value, string $fallback): string
    {
        return self::isHex($value) ? strtoupper($value) : strtoupper($fallback);
    }

    /** Texto legible sobre un fondo: blanco u oscuro según la luminancia relativa (WCAG) */
    public static function contrastText(string $hex): string
    {
        [$r, $g, $b] = array_map(function ($c) {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, sscanf(self::hexOr($hex, '#000000'), '#%02x%02x%02x'));

        $luminance = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;

        // Contraste con blanco vs con #0F172A (luminancia ≈ 0.0089)
        return (1.05 / ($luminance + 0.05)) >= (($luminance + 0.05) / 0.0589) ? '#FFFFFF' : '#0F172A';
    }

    /** Razón de contraste WCAG entre dos colores (1 a 21) */
    public static function contrastRatio(string $a, string $b): float
    {
        $lum = fn (string $hex) => array_sum(array_map(function ($c, $w) {
            $c /= 255;

            return $w * ($c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
        }, sscanf(self::hexOr($hex, '#000000'), '#%02x%02x%02x'), [0.2126, 0.7152, 0.0722]));

        [$hi, $lo] = [max($lum($a), $lum($b)), min($lum($a), $lum($b))];

        return ($hi + 0.05) / ($lo + 0.05);
    }

    /** Fondo de botón con texto blanco WCAG AA: oscurece la marca solo lo necesario; $extra oscurece más (hover) */
    public static function buttonColor(string $brand, float $extra = 0.0): string
    {
        $rgb = sscanf(self::hexOr($brand, '#000000'), '#%02x%02x%02x');
        $mix = fn (float $t) => vsprintf('#%02X%02X%02X', array_map(fn ($c) => (int) round($c * (1 - $t)), $rgb));

        $t = 0.0;
        while ($t < 1 && self::contrastRatio($mix($t), '#FFFFFF') < 4.5) {
            $t = min(1, $t + 0.02);
        }

        return $mix(min(1, $t + $extra));
    }

    /** "#1E40AF" → "30, 64, 175" para rgba(var(--x-rgb), a) */
    public static function rgbList(string $hex): string
    {
        return implode(', ', sscanf(self::hexOr($hex, '#000000'), '#%02x%02x%02x'));
    }

    public static function publicUrl(?string $path): ?string
    {
        return $path ? asset('storage/' . ltrim($path, '/')) : null;
    }
}
