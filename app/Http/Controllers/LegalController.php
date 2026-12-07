<?php

namespace App\Http\Controllers;

use App\Models\Consentimiento;
use App\Services\DocumentosLegales;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Términos y Condiciones y Política de Tratamiento de Datos Personales. */
class LegalController extends Controller
{
    /** Público: el documento vigente, en secciones listas para mostrar (web y app). */
    public function mostrar(string $documento)
    {
        if (!in_array($documento, DocumentosLegales::DOCUMENTOS, true)) {
            return response()->json(['mensaje' => 'Documento no encontrado.'], 404);
        }

        return response()->json(DocumentosLegales::obtener($documento))
            ->header('Cache-Control', 'public, max-age=3600');
    }

    /**
     * El usuario acepta la versión vigente de los documentos (aviso al entrar cuando hay una
     * versión nueva o la cuenta se creó con Google).
     */
    public function aceptar(Request $request)
    {
        $usuario = JWTAuth::user();
        $datos = $request->validate([
            'documentos' => 'required|array|min:1',
            'documentos.*' => 'in:' . implode(',', DocumentosLegales::DOCUMENTOS),
        ]);

        foreach (array_unique($datos['documentos']) as $documento) {
            Consentimiento::registrar($usuario, $documento, true, 'aviso', $request);
        }

        return response()->json([
            'mensaje' => 'Gracias por aceptar.',
            'legal_pendiente' => DocumentosLegales::pendientes($usuario),
        ]);
    }
}
