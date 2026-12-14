<?php

namespace App\Http\Controllers\Api\Config;

use App\Http\Controllers\Controller;
use App\Models\ConfiguracionNegocio;
use App\Services\AuditoriaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class NegocioApiController extends Controller
{
    // GET /configuracion/negocio
    public function mostrar()
    {
        return response()->json([
            'success' => 1,
            'data'    => ConfiguracionNegocio::actual(),
        ]);
    }

    // GET /configuracion/ticket-cierre (configuracion.gestionar): qué imprime el ticket de cierre de turno
    public function ticketCierre()
    {
        return response()->json([
            'success'   => 1,
            'data'      => ConfiguracionNegocio::actual()->seccionesCierre(),
            'secciones' => ConfiguracionNegocio::SECCIONES_CIERRE + ['por_comprar' => 'Por comprar (productos en su mínimo o debajo)'],
        ]);
    }

    // PUT /configuracion/ticket-cierre (configuracion.gestionar)
    public function actualizarTicketCierre(Request $request)
    {
        $claves = array_keys(ConfiguracionNegocio::SECCIONES_CIERRE);
        $datos = $request->validate(
            collect($claves)->push('por_comprar')->mapWithKeys(fn ($c) => [$c => 'sometimes|boolean'])->all()
        );

        $config = ConfiguracionNegocio::actual();
        $antes  = $config->toArray();
        $secciones = $config->seccionesCierre();

        $config->update([
            'ticket_cierre'      => collect($claves)->mapWithKeys(fn ($c) => [$c => (bool) ($datos[$c] ?? $secciones[$c])])->all(),
            'ticket_por_comprar' => (bool) ($datos['por_comprar'] ?? $secciones['por_comprar']),
        ]);

        AuditoriaService::registrar('configuracion', 'ticket_cierre', $config, $antes, $config->fresh()->toArray());

        return response()->json([
            'success' => 1,
            'message' => 'Ticket de cierre guardado',
            'data'    => $config->fresh()->seccionesCierre(),
        ]);
    }

    // PUT /configuracion/orden-menu (configuracion.gestionar): orden de los botones del menú de inicio.
    // Lista de claves de módulo de la tablet; vacía = orden de fábrica
    public function actualizarOrdenMenu(Request $request)
    {
        $datos = $request->validate([
            'orden'   => 'present|array|max:50',
            'orden.*' => 'string|max:40|distinct',
        ]);

        $config = ConfiguracionNegocio::actual();
        $antes  = $config->orden_menu;
        $orden  = array_values($datos['orden']);
        $config->update(['orden_menu' => $orden ?: null]);

        AuditoriaService::registrar('configuracion', 'orden_menu', $config, ['orden_menu' => $antes], ['orden_menu' => $orden ?: null]);

        return response()->json([
            'success'    => 1,
            'message'    => $orden ? 'Orden del menú guardado' : 'El menú vuelve al orden de fábrica',
            'orden_menu' => $orden ?: null,
        ]);
    }

    // POST /configuracion/negocio (multipart, por el logo)
    public function actualizar(Request $request)
    {
        // El logo solo se valida si viene un archivo: la tablet manda los datos que leyó (con el
        // nombre del logo actual como texto) y eso no es cambiar el logo
        $entrada = $request->hasFile('logo') ? $request->all() : $request->except('logo');
        $validator = validator($entrada, [
            'nombre'                  => 'required|string|max:200',
            'razon_social'            => 'nullable|string|max:200',
            'nit'                     => 'nullable|string|max:30',
            'nrc'                     => 'nullable|string|max:30',
            'actividad_economica'     => 'nullable|string|max:200',
            'tipo_establecimiento'    => 'nullable|string|max:100',
            'direccion'               => 'nullable|string|max:300',
            'telefono'                => 'nullable|string|max:30',
            'correo'                  => 'nullable|email|max:100',
            'logo'                    => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'moneda'                  => 'required|string|size:3',
            'simbolo_moneda'          => 'required|string|max:5',
            'permitir_stock_negativo' => 'required|boolean',
            'descuento_max_sin_autorizacion' => 'nullable|numeric|min:0|max:100',
            'cierre_ciego'            => 'nullable|boolean',
            'aviso_cambio'            => 'nullable|boolean',
            'ticket_por_comprar'      => 'nullable|boolean',
            'mensaje_ticket'          => 'nullable|string|max:500',
        ], [
            'nombre.required'         => 'El nombre del negocio es requerido',
            'correo.email'            => 'El correo no es válido',
            'logo.image'              => 'El logo debe ser una imagen válida',
            'logo.mimes'              => 'El logo debe ser JPG o PNG',
            'logo.max'                => 'El logo debe pesar menos de 2MB',
            'moneda.required'         => 'La moneda es requerida',
            'moneda.size'             => 'La moneda debe tener 3 caracteres (ej. USD)',
            'simbolo_moneda.required' => 'El símbolo de moneda es requerido',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $config    = ConfiguracionNegocio::actual();
        $antes     = $config->toArray();
        $logoNuevo = null;

        try {
            $datos = $validator->safe()->except('logo');
            if (array_key_exists('descuento_max_sin_autorizacion', $datos)) {
                $datos['descuento_max_sin_autorizacion'] = (float) ($datos['descuento_max_sin_autorizacion'] ?? 0);
            }

            // Normalizar booleanos que llegan como string desde multipart
            foreach (['permitir_stock_negativo', 'cierre_ciego', 'aviso_cambio', 'ticket_por_comprar'] as $campo) {
                if (array_key_exists($campo, $datos)) {
                    $datos[$campo] = filter_var($datos[$campo], FILTER_VALIDATE_BOOLEAN);
                }
            }

            if ($request->hasFile('logo')) {
                $foto      = $request->file('logo');
                $logoNuevo = 'logo_' . time() . '_' . Str::random(10) . '.' . $foto->getClientOriginalExtension();
                $foto->move(Storage::disk('archivos')->path(''), $logoNuevo);
                $datos['logo'] = $logoNuevo;
            }

            $logoAnterior = $config->logo;
            $config->update($datos);

            // Borrar el logo anterior solo si se reemplazó correctamente
            if ($logoNuevo && $logoAnterior && Storage::disk('archivos')->exists($logoAnterior)) {
                Storage::disk('archivos')->delete($logoAnterior);
            }

            AuditoriaService::registrar('configuracion', 'actualizar', $config, $antes, $config->fresh()->toArray());

            return response()->json([
                'success' => 1,
                'message' => 'Configuración guardada correctamente',
                'data'    => $config->fresh(),
            ]);

        } catch (\Throwable $e) {
            if ($logoNuevo && Storage::disk('archivos')->exists($logoNuevo)) {
                Storage::disk('archivos')->delete($logoNuevo);
            }

            Log::error('Error al guardar configuración del negocio: ' . $e->getMessage());

            return response()->json([
                'success' => 0,
                'message' => 'Error al guardar la configuración',
            ], 500);
        }
    }
}
