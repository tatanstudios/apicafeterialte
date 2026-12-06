<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\Administrador;
use App\Services\AuditoriaService;
use App\Services\AutorizacionService;
use App\Services\CajaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;

class AuthApiController extends Controller
{
    public function me(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'nombre' => $user->nombre,
            'email' => $user->email,
            'roles' => $user->getRoleNames(),
            'permissions' => $user->getAllPermissions()->pluck('name'),
            // Caja fija: sin «caja.elegir_caja» el usuario trabaja solo en ella (los clientes la usan en vez de la del dispositivo)
            'elige_caja' => CajaService::eligeCaja($user),
            'caja_id' => $user->caja_id,
            'caja_nombre' => $user->caja?->nombre,
            'tiene_pin' => !empty($user->pin),
            'pin_actualizado_at' => $user->pin_actualizado_at?->format('Y-m-d H:i'),
            // Código de seguridad para autorizar en la tablet de otro (solo lo usa quien puede autorizar)
            'tiene_codigo_seguridad' => !empty($user->codigo_seguridad),
            'codigo_seguridad_actualizado_at' => $user->codigo_seguridad_actualizado_at?->format('Y-m-d H:i'),
        ]);
    }

    /**
     * PUT /me/codigo-seguridad {password_actual, codigo, codigo_confirmation}: el código con el que
     * se autoriza en la tablet de otro (anular un gasto, una venta...). Debe ser distinto del PIN
     * de entrar a la app; desde que existe, ni ese PIN ni la contraseña sirven para autorizar.
     */
    public function cambiarCodigoSeguridad(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'password_actual' => 'required|string',
            'codigo'          => 'required|digits_between:4,8|confirmed',
        ], [
            'password_actual.required' => 'Escribe tu contraseña actual',
            'codigo.required'          => 'Escribe el código de seguridad nuevo',
            'codigo.digits_between'    => 'El código debe tener de 4 a 8 números',
            'codigo.confirmed'         => 'La confirmación no coincide con el código',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        if (!Hash::check($request->input('password_actual'), $user->password)) {
            return response()->json(['success' => false, 'message' => 'La contraseña actual no es correcta'], 422);
        }
        // Que no se pueda adivinar con el PIN de entrar: el de cualquier usuario (los meseros lo conocen)
        if (AutorizacionService::pinEnUso($request->input('codigo'), 0)) {
            return response()->json(['success' => false, 'message' => 'El código de seguridad no puede ser igual a un PIN de entrar a la app, elige otro'], 422);
        }

        $antes = $user->codigo_seguridad_actualizado_at?->toDateTimeString();
        $user->forceFill(['codigo_seguridad' => $request->input('codigo'), 'codigo_seguridad_actualizado_at' => now()])->save();

        AuditoriaService::registrar('usuarios', 'cambiar_codigo_seguridad', $user,
            ['codigo_seguridad_actualizado_at' => $antes], ['codigo_seguridad_actualizado_at' => $user->codigo_seguridad_actualizado_at->toDateTimeString()]);

        return response()->json([
            'success' => 1,
            'message' => 'Código de seguridad guardado',
            'codigo_seguridad_actualizado_at' => $user->codigo_seguridad_actualizado_at->format('Y-m-d H:i'),
        ]);
    }

    // PUT /me/pin {password_actual, pin, pin_confirmation}: cada quien cambia su PIN de autorización
    public function cambiarPin(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'password_actual' => 'required|string',
            'pin'             => 'required|digits_between:4,6|confirmed',
        ], [
            'password_actual.required' => 'Escribe tu contraseña actual',
            'pin.required'             => 'Escribe el PIN nuevo',
            'pin.digits_between'       => 'El PIN debe tener de 4 a 6 números',
            'pin.confirmed'            => 'La confirmación no coincide con el PIN',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        if (!Hash::check($request->input('password_actual'), $user->password)) {
            return response()->json(['success' => false, 'message' => 'La contraseña actual no es correcta'], 422);
        }
        if (AutorizacionService::pinEnUso($request->input('pin'), $user->id)) {
            return response()->json(['success' => false, 'message' => 'Ese PIN no está disponible, elige otro'], 422);
        }

        $antes = $user->pin_actualizado_at?->toDateTimeString();
        $user->forceFill(['pin' => $request->input('pin'), 'pin_actualizado_at' => now()])->save();

        AuditoriaService::registrar('usuarios', 'cambiar_pin', $user, ['pin_actualizado_at' => $antes], ['pin_actualizado_at' => $user->pin_actualizado_at->toDateTimeString()]);

        return response()->json([
            'success' => 1,
            'message' => 'PIN guardado',
            'pin_actualizado_at' => $user->pin_actualizado_at->format('Y-m-d H:i'),
        ]);
    }

    /**
     * PUT /me/perfil {email, password?, password_confirmation?, pin}: cada quien cambia su correo y su
     * contraseña. La contraseña vacía no se cambia. Se confirma con su propio PIN (o con su
     * contraseña actual si todavía no tiene PIN).
     */
    public function actualizarPerfil(Request $request)
    {
        $user = $request->user();
        $validator = Validator::make($request->all(), [
            'email'    => 'required|email|max:100|unique:administradores,email,' . $user->id,
            'password' => 'nullable|string|min:8|max:100|confirmed',
            'pin'      => 'required|string',
        ], [
            'email.required'     => 'Escribe tu correo',
            'email.email'        => 'El correo no es válido',
            'email.unique'       => 'Ese correo ya lo usa otra persona',
            'password.min'       => 'La contraseña nueva debe tener al menos 8 caracteres',
            'password.confirmed' => 'La confirmación no coincide con la contraseña nueva',
            'pin.required'       => $user->pin ? 'Escribe tu PIN para confirmar' : 'Escribe tu contraseña actual para confirmar',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        // Mismo control de intentos que al desbloquear
        $clave = 'perfil:' . $user->id;
        if (RateLimiter::tooManyAttempts($clave, AutorizacionService::INTENTOS_ENTRAR)) {
            $segundos = RateLimiter::availableIn($clave);
            return response()->json(['success' => false, 'message' => "Demasiados intentos. Espera {$segundos} segundos.", 'segundos' => $segundos], 429);
        }
        $codigo = trim((string) $request->input('pin'));
        $valido = $user->pin ? Hash::check($codigo, $user->pin) : Hash::check($codigo, $user->password);
        if (!$valido) {
            RateLimiter::hit($clave, 60);
            return response()->json(['success' => false, 'message' => $user->pin ? 'PIN incorrecto' : 'Contraseña incorrecta'], 422);
        }
        RateLimiter::clear($clave);

        $antes = ['email' => $user->email];
        $cambios = ['email' => trim($request->input('email'))];
        $cambiaClave = filled($request->input('password'));
        if ($cambiaClave) {
            $cambios['password'] = $request->input('password');
        }
        $user->forceFill($cambios)->save();

        AuditoriaService::registrar('usuarios', 'actualizar_perfil', $user, $antes,
            ['email' => $user->email] + ($cambiaClave ? ['password' => 'cambiada'] : []));

        return response()->json([
            'success' => 1,
            'message' => $cambiaClave ? 'Perfil guardado. Usa la contraseña nueva la próxima vez que entres con correo.' : 'Perfil guardado',
            'email'   => $user->email,
        ]);
    }

    // POST /me/desbloquear {codigo}: quita el bloqueo de pantalla con tu PIN (o tu contraseña si no tienes PIN)
    public function desbloquear(Request $request)
    {
        $codigo = trim((string) $request->input('codigo'));
        if ($codigo === '') {
            return response()->json(['success' => false, 'message' => 'Escribe tu PIN'], 422);
        }

        $user = $request->user();
        $clave = 'desbloquear:' . $user->id;
        if (RateLimiter::tooManyAttempts($clave, AutorizacionService::INTENTOS_ENTRAR)) {
            $segundos = RateLimiter::availableIn($clave);
            return response()->json(['success' => false, 'message' => "Demasiados intentos. Espera {$segundos} segundos.", 'segundos' => $segundos], 429);
        }

        $valido = ($user->pin && Hash::check($codigo, $user->pin)) || Hash::check($codigo, $user->password);
        if (!$valido) {
            RateLimiter::hit($clave, 60);
            return response()->json(['success' => false, 'message' => $user->pin ? 'PIN incorrecto' : 'Contraseña incorrecta'], 422);
        }

        RateLimiter::clear($clave);
        return response()->json(['success' => 1]);
    }

    /**
     * POST /me/cambiar-usuario {pin}: en la tablet bloqueada, quien escribe su PIN entra con su
     * propia sesión sin correo ni contraseña (una sola tablet para varios meseros). El PIN no se
     * repite entre usuarios, así que identifica a la persona. La sesión anterior se cierra.
     */
    public function cambiarUsuario(Request $request)
    {
        $pin = trim((string) $request->input('pin'));
        if ($pin === '') {
            return response()->json(['success' => false, 'message' => 'Escribe tu PIN'], 422);
        }

        $actual = $request->user();
        $token = $actual->currentAccessToken();
        // Por dispositivo: el límite no se reinicia al cambiar de persona
        $clave = 'cambiar_usuario:' . ($token instanceof PersonalAccessToken ? $token->id : $actual->id);
        if (RateLimiter::tooManyAttempts($clave, AutorizacionService::INTENTOS_ENTRAR)) {
            $segundos = RateLimiter::availableIn($clave);
            return response()->json(['success' => false, 'message' => "Demasiados intentos. Espera {$segundos} segundos.", 'segundos' => $segundos], 429);
        }

        $nuevo = AutorizacionService::usuarioPorPin($pin);
        if (!$nuevo) {
            RateLimiter::hit($clave, 60);
            return response()->json(['success' => false, 'message' => 'PIN incorrecto'], 422);
        }
        RateLimiter::clear($clave);

        // La misma persona: solo desbloquea
        if ($nuevo->id === $actual->id) {
            return response()->json(['success' => 1, 'cambio' => false, 'usuario_id' => $actual->id]);
        }

        $dispositivo = $token instanceof PersonalAccessToken ? $token->name : 'tablet-meseros';
        // Como al entrar: la sesión no vence hasta cerrar sesión
        $plano = $nuevo->createToken($dispositivo)->plainTextToken;

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
        $nuevo->forceFill(['ultimo_acceso' => now()])->save();

        AuditoriaService::registrar('auth', 'cambio_usuario', $nuevo, null,
            ['dispositivo' => $dispositivo, 'antes' => $actual->nombre], null, $nuevo->id);

        return response()->json(['success' => 1, 'cambio' => true, 'usuario_id' => $nuevo->id, 'token' => $plano]);
    }

    // DELETE /admin/usuarios/{usuario}/pin: el administrador borra el PIN de quien lo olvidó;
    // esa persona desbloquea con su contraseña y crea uno nuevo en "Mi cuenta"
    public function resetearPin(Administrador $usuario)
    {
        if (!$usuario->pin) {
            return response()->json(['success' => false, 'message' => "{$usuario->nombre} no tiene PIN"], 422);
        }

        $antes = $usuario->pin_actualizado_at?->toDateTimeString();
        $usuario->forceFill(['pin' => null, 'pin_actualizado_at' => null])->save();

        AuditoriaService::registrar('usuarios', 'resetear_pin', $usuario, ['pin_actualizado_at' => $antes], ['pin_actualizado_at' => null]);

        return response()->json(['success' => 1, 'message' => "PIN de {$usuario->nombre} borrado. Ahora entra con su contraseña y crea uno nuevo."]);
    }
}
