<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Rules\SafeUpload;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Support\PrivateFile;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Signatory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Apoderados y gerentes: quién valida requerimientos, quién autoriza pagos y quién es el representante
 * legal, el único que firma la solicitud de cotización, la OC/OS y la OP.
 * Un usuario = un apoderado (se vincula a la cuenta que ya existe, sin duplicar personas).
 */
class SignatoryWebController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): Response
    {
        return Inertia::render('Finance/Pages/Signatories/Index', [
            'signatories' => Signatory::with('user:id,first_name,last_name,email,document_number')->orderByDesc('is_active')->get()
                ->map(fn (Signatory $s) => $s->only(['id', 'user_id', 'position', 'can_authorize', 'can_approve', 'is_legal_representative', 'is_active']) + [
                    'name' => $s->user?->full_name, 'email' => $s->user?->email, 'dni' => $s->user?->document_number,
                    'has_signature' => (bool) $s->signature_path,
                ]),
            'express_limit' => current_tenant_id_or_null() ? Requisition::expressLimit(Tenant::find(current_tenant_id_or_null())) : null,
            'users' => self::eligible()->whereNotIn('id', Signatory::pluck('user_id'))
                ->orderBy('first_name')->limit(1000)->get(['id', 'first_name', 'last_name', 'document_number'])
                ->map(fn (User $u) => ['id' => $u->id, 'label' => trim("{$u->full_name} · {$u->document_number}", ' ·')]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(current_tenant_id_or_null(), 422, 'Elige una empresa.');
        $data = $this->validated($request, true);
        $data['signature_path'] = $this->storeSignature($request);
        unset($data['signature']);
        $signatory = Signatory::create($data);
        $this->keepOneLegalRepresentative($signatory);
        $this->audit->log('signatory.created', $signatory, ['user_id' => $signatory->user_id] + $signatory->only(self::POWERS));

        return back()->with('success', 'Apoderado registrado.');
    }

    /** POST: puede traer la firma nueva */
    public function update(Request $request, int $id): RedirectResponse
    {
        $signatory = Signatory::findOrFail($id);
        $data = $this->validated($request, false, $signatory);
        unset($data['signature'], $data['user_id']);
        if ($request->hasFile('signature')) {
            if ($signatory->signature_path) {
                Storage::disk(Signatory::DISK)->delete($signatory->signature_path);
            }
            $data['signature_path'] = $this->storeSignature($request);
        }
        $signatory->update($data);
        $this->keepOneLegalRepresentative($signatory);
        $this->audit->log('signatory.updated', $signatory, ['is_active' => $signatory->is_active] + $signatory->only(self::POWERS));

        return back()->with('success', 'Apoderado actualizado.');
    }

    /** Tope del Requerimiento Express de la empresa: bajo ese monto no pasa por gerencia (0 = sin Express) */
    public function expressLimit(Request $request): RedirectResponse
    {
        abort_unless(current_tenant_id_or_null(), 422, 'Elige una empresa.');
        $data = $request->validate(['express_limit' => ['required', 'integer', 'min:0', 'max:100000']], [], ['express_limit' => 'el tope']);
        $tenant = Tenant::findOrFail(current_tenant_id_or_null());
        $before = Requisition::expressLimit($tenant);
        $settings = (array) $tenant->settings;
        data_set($settings, 'finance.express_limit', (int) $data['express_limit']);
        $tenant->update(['settings' => $settings]);
        $this->audit->log('tenant.express_limit_updated', $tenant, ['from' => $before, 'to' => (int) $data['express_limit']]);

        return back()->with('success', $data['express_limit'] > 0 ? "Express: gastos menores a S/ {$data['express_limit']}." : 'Requerimiento Express desactivado.');
    }

    public function signature(int $id)
    {
        $signatory = Signatory::findOrFail($id);

        return PrivateFile::response(Signatory::DISK, $signatory->signature_path);
    }

    private function storeSignature(Request $request): ?string
    {
        return $request->file('signature')?->store('finance/' . current_tenant_id_or_null() . '/signatures', Signatory::DISK);
    }

    private const POWERS = ['can_authorize', 'can_approve', 'is_legal_representative'];

    /** Personas de la empresa y las de otra del grupo con acceso asignado a esta */
    public static function eligible(): Builder
    {
        $tenantId = current_tenant_id_or_null();

        return User::withoutGlobalScopes()->whereNull('deleted_at')->where('status', 'active')->whereNotNull('tenant_id')
            ->when($tenantId, fn ($q) => $q->where(fn ($w) => $w->where('tenant_id', $tenantId)
                ->orWhereIn('id', DB::table('user_tenant_access')->where('tenant_id', $tenantId)->select('user_id'))));
    }

    /** Un solo representante legal por empresa */
    private function keepOneLegalRepresentative(Signatory $signatory): void
    {
        if ($signatory->is_legal_representative) {
            Signatory::where('tenant_id', $signatory->tenant_id)->whereKeyNot($signatory->id)->update(['is_legal_representative' => false]);
        }
    }

    private function validated(Request $request, bool $creating, ?Signatory $signatory = null): array
    {
        return $request->validate([
            'user_id'       => $creating
                ? ['required', fn ($attribute, $value, $fail) => self::eligible()->whereKey($value)->exists() || $fail('Elige una persona activa con acceso a esta empresa.'), Rule::unique('signatories')->where('tenant_id', current_tenant_id_or_null())]
                : ['prohibited'],
            'position'      => ['required', 'string', 'max:100'],
            'can_authorize' => ['boolean'],
            'can_approve'   => ['boolean', function ($attribute, $value, $fail) use ($request, $signatory) {
                $person = $signatory?->user ?? User::withoutGlobalScopes()->find($request->input('user_id'));
                if ($value && $person && ! $person->hasPermission('requisitions.approve')) {
                    $fail('Su rol no puede aprobar requerimientos: actívalo en Roles y permisos, para su rol o solo para esta persona.');
                }
            }],
            'is_legal_representative' => ['boolean'],
            'is_active'     => ['boolean'],
            'signature'     => ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048', new SafeUpload(['image/png', 'image/jpeg'])],
        ], [
            'user_id.unique' => 'Esa persona ya es apoderado.',
            'signature.mimes' => 'La firma debe ser una imagen PNG o JPG.',
            'signature.max'   => 'La firma pesa más de 2 MB.',
        ], ['user_id' => 'la persona', 'position' => 'el cargo', 'signature' => 'la firma']);
    }
}
