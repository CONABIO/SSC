<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Curso;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class CursoController extends Controller
{
    public function index()
    {
        if (Auth::user()->idRol == 1) {
            return redirect()->route('dashboardAdmin');
        }

        $idEmpleado = Auth::user()->idEmpleado ?? Auth::id();

        $cursosCatalogo = DB::table('cat_cursosemarnat')->get();

        $otrosCursos = Curso::where('idEmpleado', $idEmpleado)
            ->where('obligatorio', 0)
            ->get();

        $obligatoriosEntregados = Curso::where('idEmpleado', $idEmpleado)
            ->where('obligatorio', 1)
            ->pluck('nombre')
            ->toArray();

        $obligatoriosCompletados = count($obligatoriosEntregados);

        $totalHoras = Curso::where('idEmpleado', $idEmpleado)->sum('horas');

        return view('dashboard', compact(
            'cursosCatalogo',
            'otrosCursos',
            'obligatoriosCompletados',
            'obligatoriosEntregados',
            'totalHoras'
        ));
    }

    public function storeOtro(Request $request)
    {
        $request->validate([
            'nombre_curso'    => 'required|string|max:255',
            'horas'           => 'required|integer|min:1',
            'calificacion'    => 'required|numeric|min:0|max:10',
            'constancia_otro' => 'required|file|mimes:pdf,png,jpg,jpeg|max:5120',
        ]);

        $usuario = Auth::user();
        $rutaArchivo = null;

        if ($request->hasFile('constancia_otro')) {
            $rutaArchivo = $request->file('constancia_otro')->store('evidencias', 'public');
        }

        $curso = Curso::create([
            'idEmpleado'       => $usuario->idEmpleado ?? $usuario->id,
            'nombre'           => $request->nombre_curso,
            'obligatorio'      => 0,
            'validadoSemarnat' => 0,
            'horas'            => $request->horas,
            'periodo'          => $request->periodo,
            'calificacion'     => $request->calificacion,
            'evidencia'        => $rutaArchivo,
        ]);

        if ($request->boolean('enviar_correo')) {
            $resultadoCorreo = $this->enviarConstanciasPorCorreo(
                $usuario,
                $curso,
                $request->file('constancia_otro')
            );

            return redirect()->back()
                ->with($resultadoCorreo['tipo'], $resultadoCorreo['mensaje'])
                ->with('seccion', 'otros');
        }

        return redirect()->back()
            ->with('success', 'Curso registrado exitosamente.')
            ->with('seccion', 'otros');
    }

    public function validarSemarnat(Request $request)
    {
        $request->validate([
            'curso_id'             => 'required',
            'comprobante_semarnat' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $curso = Curso::findOrFail($request->curso_id);

        $ruta = $request->file('comprobante_semarnat')->store('validaciones_semarnat', 'public');

        $curso->validadoSemarnat = 1;
        $curso->validacion = $ruta;
        $curso->save();

        return redirect()->back()
            ->with('success', 'El curso "' . $curso->nombre . '" ha sido marcado como validado por SEMARNAT.')
            ->with('seccion', 'semarnat');
    }

    public function destroy($id)
    {
        $idEmpleado = Auth::user()->idEmpleado ?? Auth::id();
        $curso = Curso::where('id', $id)
            ->where('idEmpleado', $idEmpleado)
            ->firstOrFail();

        if ($curso->evidencia && Storage::disk('public')->exists($curso->evidencia)) {
            Storage::disk('public')->delete($curso->evidencia);
        }
        if ($curso->validacion && Storage::disk('public')->exists($curso->validacion)) {
            Storage::disk('public')->delete($curso->validacion);
        }

        $curso->delete();

        return redirect()->back()
            ->with('success', 'Curso eliminado exitosamente.')
            ->with('seccion', 'otros');
    }

    public function storeObligatorio(Request $request)
    {
        $request->validate([
            'curso_id'     => 'required|integer',
            'nombre_curso' => 'required|string|max:255',
            'horas'        => 'required|integer|min:1',
            'calificacion' => 'required|numeric|min:0|max:10',
            'periodo'      => 'required|integer|between:2025,2030',
            'constancia'   => 'required|file|mimes:pdf|max:5120',
        ]);

        $usuario = Auth::user();
        $rutaArchivo = null;

        if ($request->hasFile('constancia')) {
            $rutaArchivo = $request->file('constancia')->store('evidencias', 'public');
        }

        $curso = Curso::create([
            'idEmpleado'       => $usuario->idEmpleado ?? $usuario->id,
            'nombre'           => $request->nombre_curso,
            'obligatorio'      => 1,
            'validadoSemarnat' => 0,
            'horas'            => $request->horas,
            'calificacion'     => $request->calificacion,
            'periodo'          => $request->periodo,
            'evidencia'        => $rutaArchivo,
        ]);

        if ($request->boolean('enviar_correo')) {
            $resultadoCorreo = $this->enviarConstanciasPorCorreo(
                $usuario,
                $curso,
                $request->file('constancia')
            );

            return redirect()->back()
                ->with($resultadoCorreo['tipo'], $resultadoCorreo['mensaje'])
                ->with('seccion', 'obligatorios');
        }

        return redirect()->back()
            ->with('success', 'Curso obligatorio acreditado exitosamente.')
            ->with('seccion', 'obligatorios');
    }

    private function enviarConstanciasPorCorreo($usuario, Curso $curso, $archivo): array
    {
        $correoEmpleado = trim($usuario->correo ?? $usuario->email ?? '');
        $tieneCorreoValido = filter_var($correoEmpleado, FILTER_VALIDATE_EMAIL);
        try {
            Mail::to('centro.capacitacion@semarnat.gob.mx')->send(
                new \App\Mail\ConstanciaObligatorioMailable($usuario, $curso, $archivo)
            );
        } catch (TransportExceptionInterface $e) {
            Log::error('Error SMTP al enviar constancia a SEMARNAT: ' . $e->getMessage(), [
                'curso_id'   => $curso->id,
                'idEmpleado' => $curso->idEmpleado,
            ]);

            return [
                'tipo'    => 'warning',
                'mensaje' => 'Tu curso se registró correctamente, <strong>pero no fue posible conectarse con el servidor de correo</strong> para enviarlo automáticamente.<br><br>Por favor envía tu constancia manualmente a <strong>centro.capacitacion@semarnat.gob.mx</strong>.',
            ];
        } catch (\Throwable $e) {
            Log::error('Error inesperado al enviar constancia a SEMARNAT: ' . $e->getMessage(), [
                'curso_id'   => $curso->id,
                'idEmpleado' => $curso->idEmpleado,
            ]);

            return [
                'tipo'    => 'warning',
                'mensaje' => 'Tu curso se registró correctamente, pero ocurrió un error al generar o enviar el correo. Por favor envía tu constancia manualmente a <strong>centro.capacitacion@semarnat.gob.mx</strong>.',
            ];
        }

        if ($tieneCorreoValido) {
            try {
                Mail::to($correoEmpleado)->send(
                    new \App\Mail\ConstanciaObligatorioMailable(
                        $usuario,
                        $curso,
                        $archivo,
                        'talento.humano@conabio.gob.mx',
                        'Sistema de Seguimiento de Capacitación',
                        true
                    )
                );

                return [
                    'tipo'    => 'success',
                    'mensaje' => "Constancia enviada a centro.capacitacion@semarnat.gob.mx y comprobante enviado a {$correoEmpleado}.",
                ];
            } catch (\Throwable $e) {
                Log::warning('Constancia enviada a SEMARNAT, pero falló copia al empleado: ' . $e->getMessage(), [
                    'curso_id'       => $curso->id,
                    'correoEmpleado' => $correoEmpleado,
                ]);

                return [
                    'tipo'    => 'warning',
                    'mensaje' => "Tu constancia <strong>sí fue enviada a centro.capacitacion@semarnat.gob.mx</strong>, pero no fue posible enviar tu copia de comprobante a <strong>{$correoEmpleado}</strong>.",
                ];
            }
        }

        return [
            'tipo'    => 'success',
            'mensaje' => 'Constancia enviada a centro.capacitacion@semarnat.gob.mx.',
        ];
    }

    public function verEvidencia($id)
    {
        $curso = Curso::findOrFail($id);
        $user = Auth::user();
        $idEmpleadoActual = $user->idEmpleado ?? $user->id;

        if ($curso->idEmpleado != $idEmpleadoActual && $user->idRol != 1) {
            abort(403, 'No tienes permiso para ver esta constancia.');
        }

        if (!$curso->evidencia) {
            abort(404, 'El registro no tiene constancia asociada.');
        }

        if (Storage::disk('public')->exists($curso->evidencia)) {
            return response()->file(Storage::disk('public')->path($curso->evidencia));
        }

        if (Storage::disk('local')->exists($curso->evidencia)) {
            return response()->file(Storage::disk('local')->path($curso->evidencia));
        }

        abort(404, 'La constancia física no se encuentra en el servidor.');
    }

    public function verValidacion($id)
    {
        $curso = Curso::findOrFail($id);
        $usuario = Auth::user();
        $idEmpleadoActual = $usuario->idEmpleado ?? $usuario->id;
        if ($curso->idEmpleado != $idEmpleadoActual && $usuario->idRol != 1) {
            abort(403, 'No tienes permiso para ver este comprobante.');
        }

        if (!$curso->validacion) {
            abort(404, 'El curso no tiene respuesta SEMARNAT asociada.');
        }

        if (Storage::disk('public')->exists($curso->validacion)) {
            return response()->file(Storage::disk('public')->path($curso->validacion));
        }

        if (Storage::disk('local')->exists($curso->validacion)) {
            return response()->file(Storage::disk('local')->path($curso->validacion));
        }

        abort(404, 'El comprobante de validación no se encuentra en el servidor.');
    }
}
