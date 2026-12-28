<?php
/**
 * @api-endpoint
 * @api-summary Fila: senha chamada, em espera e quem está na fila
 * @api-description Uma fila de um evento como o público a vê: a última senha chamada, as que estão em espera na porta (com o prazo) e as que aguardam, em ordem, cada uma com carro e equipe. Contrato completo em docs/results-api.md.
 * @api-method GET
 * @api-method-description Somente leitura, dados públicos. Qualquer origem (CORS *). Cache público de 2 segundos enquanto o evento não terminou, longo depois.
 * @api-param evt string required Código do evento (ex.: 26BR)
 * @api-param id integer required Número da fila no evento (ex.: 2)
 * @api-response 200 A fila
 * @api-response 400 Parâmetro ausente, inválido ou desconhecido
 * @api-response 404 Evento ou fila inexistente
 * @api-response 429 Limite de requisições excedido
 */

require_once(__DIR__ . '/../../src/bootstrap.php');

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\FilaEndpoint;

Endpoint::serve(FilaEndpoint::PARAMS, [FilaEndpoint::class, 'handle']);
