<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ClientesDaApi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autenticação server-to-server da API v1 (header `X-API-Key`), uma chave por cliente
 * ({@see ClientesDaApi}: `API_KEYS` e a `API_KEY` antiga como `padrao`). Fail-closed como no KYC e no
 * MED: sem chave configurada a API está desligada (503), chave errada é 401 - comparação em tempo
 * constante. O cliente identificado fica em `$request->attributes->get('api_cliente')`.
 */
final class ApiKeyMiddleware
{
    public const ATRIBUTO = 'api_cliente';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! ClientesDaApi::configurada()) {
            return response()->json(['error' => 'API desligada: API_KEY ou API_KEYS não configuradas neste ambiente.'], 503);
        }

        $cliente = ClientesDaApi::identificar((string) $request->header('X-API-Key'));

        if ($cliente === null) {
            return response()->json(['error' => 'Não autorizado.'], 401);
        }

        $request->attributes->set(self::ATRIBUTO, $cliente);

        return $next($request);
    }

    /** O cliente da API que fez a chamada (`padrao` fora do middleware). */
    public static function cliente(Request $request): string
    {
        return (string) ($request->attributes->get(self::ATRIBUTO) ?? ClientesDaApi::PADRAO);
    }
}
