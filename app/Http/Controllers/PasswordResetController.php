<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PasswordResetController extends Controller
{
    private const MINUTOS_VALIDEZ = 60;

    // Paso 1: el usuario pide el enlace.
    // Responde lo mismo exista o no el correo, para no revelar qué correos están registrados.
    public function enviarEnlace(Request $request)
    {
        $datos = $request->validate([
            'email' => 'required|email',
            'lang'  => 'nullable|in:es,en,fr,pt',
        ]);

        $email = Str::lower($datos['email']);
        $lang = $datos['lang'] ?? 'es';

        $respuesta = response()->json([
            'message' => 'Si el correo está registrado, te enviamos un enlace para restablecer tu contraseña.',
        ]);

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if (!$user) {
            return $respuesta;
        }

        // El token en claro solo viaja en el correo; en la base se guarda su hash.
        $token = Str::random(64);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($token), 'created_at' => now()]
        );

        $enlace = rtrim((string) config('services.frontend.url'), '/')
            . '/restablecer?token=' . $token
            . '&email=' . urlencode($user->email);

        try {
            $this->enviarCorreo($user, $enlace, $lang);
        } catch (\Throwable $e) {
            // No se le muestra al usuario para no filtrar información; queda en los logs.
            Log::error('No se pudo enviar el correo de recuperación: ' . $e->getMessage());
        }

        return $respuesta;
    }

    // Paso 2: el usuario llega con el enlace y escribe su contraseña nueva.
    public function restablecer(Request $request)
    {
        $datos = $request->validate([
            'token'    => 'required|string',
            'email'    => 'required|email',
            'password' => 'required|string|min:6|max:255',
        ]);

        $invalido = response()->json([
            'message' => 'El enlace no es válido o ya venció.',
        ], 422);

        $fila = DB::table('password_reset_tokens')
            ->whereRaw('LOWER(email) = ?', [Str::lower($datos['email'])])
            ->first();

        if (
            !$fila
            || Carbon::parse($fila->created_at)->addMinutes(self::MINUTOS_VALIDEZ)->isPast()
            || !Hash::check($datos['token'], $fila->token)
        ) {
            return $invalido;
        }

        $user = User::whereRaw('LOWER(email) = ?', [Str::lower($datos['email'])])->first();

        if (!$user) {
            return $invalido;
        }

        $user->password = Hash::make($datos['password']);
        $user->save();

        // El token sirve una sola vez.
        DB::table('password_reset_tokens')->where('email', $fila->email)->delete();

        // Cierra las sesiones abiertas: si alguien tenía acceso, lo pierde.
        $user->tokens()->delete();

        return response()->json([
            'message' => 'Contraseña actualizada. Ya puedes iniciar sesión.',
        ]);
    }

    // Envío por la API HTTPS de Brevo (Railway bloquea SMTP).
    private function enviarCorreo(User $user, string $enlace, string $lang): void
    {
        $clave = config('services.brevo.key');
        $remitente = config('services.brevo.from_address');

        if (!$clave || !$remitente) {
            throw new \RuntimeException('Brevo no está configurado (BREVO_API_KEY o MAIL_FROM_ADDRESS).');
        }

        $t = $this->textos($lang);
        $nombre = e($user->name);
        $href = e($enlace);

        $html = "<div style=\"font-family:Arial,sans-serif;max-width:480px;margin:auto;color:#1e293b\">"
            . "<h2 style=\"color:#1e7bbf\">DBalance</h2>"
            . "<p>{$t['saludo']} {$nombre},</p>"
            . "<p>{$t['cuerpo']}</p>"
            . "<p style=\"margin:28px 0\"><a href=\"{$href}\" style=\"background:#3b9ede;color:#ffffff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:bold\">{$t['boton']}</a></p>"
            . "<p style=\"font-size:13px;color:#64748b\">{$t['vence']}</p>"
            . "<p style=\"font-size:13px;color:#64748b\">{$t['ignora']}</p>"
            . "</div>";

        Http::timeout(10)
            ->withHeaders([
                'api-key' => $clave,
                'accept'  => 'application/json',
            ])
            ->post('https://api.brevo.com/v3/smtp/email', [
                'sender' => [
                    'name'  => config('services.brevo.from_name', 'DBalance'),
                    'email' => $remitente,
                ],
                'to' => [[
                    'email' => $user->email,
                    'name'  => $user->name,
                ]],
                'subject'     => $t['asunto'],
                'htmlContent' => $html,
            ])
            ->throw();
    }

    private function textos(string $lang): array
    {
        $textos = [
            'es' => [
                'asunto' => 'Restablece tu contraseña de DBalance',
                'saludo' => 'Hola',
                'cuerpo' => 'Recibimos una solicitud para restablecer tu contraseña. Haz clic en el botón para elegir una nueva.',
                'boton'  => 'Restablecer contraseña',
                'vence'  => 'Este enlace vence en 60 minutos y solo se puede usar una vez.',
                'ignora' => 'Si no fuiste tú, ignora este correo: tu contraseña no cambiará.',
            ],
            'en' => [
                'asunto' => 'Reset your DBalance password',
                'saludo' => 'Hello',
                'cuerpo' => 'We received a request to reset your password. Click the button to choose a new one.',
                'boton'  => 'Reset password',
                'vence'  => 'This link expires in 60 minutes and can only be used once.',
                'ignora' => "If you didn't request this, ignore this email: your password will not change.",
            ],
            'fr' => [
                'asunto' => 'Réinitialisez votre mot de passe DBalance',
                'saludo' => 'Bonjour',
                'cuerpo' => 'Nous avons reçu une demande de réinitialisation de votre mot de passe. Cliquez sur le bouton pour en choisir un nouveau.',
                'boton'  => 'Réinitialiser le mot de passe',
                'vence'  => 'Ce lien expire dans 60 minutes et ne peut être utilisé qu’une seule fois.',
                'ignora' => 'Si vous n’êtes pas à l’origine de cette demande, ignorez cet e-mail : votre mot de passe ne changera pas.',
            ],
            'pt' => [
                'asunto' => 'Redefina sua senha do DBalance',
                'saludo' => 'Olá',
                'cuerpo' => 'Recebemos uma solicitação para redefinir sua senha. Clique no botão para escolher uma nova.',
                'boton'  => 'Redefinir senha',
                'vence'  => 'Este link expira em 60 minutos e só pode ser usado uma vez.',
                'ignora' => 'Se não foi você, ignore este e-mail: sua senha não será alterada.',
            ],
        ];

        return $textos[$lang] ?? $textos['es'];
    }
}
