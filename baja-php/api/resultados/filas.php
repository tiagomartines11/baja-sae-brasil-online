<?php
/**
 * @api-endpoint
 * @api-summary Filas: as abertas agora, ou as de um evento
 * @api-description Sem parâmetros, as filas abertas ou com abertura programada dos eventos não finalizados do programa deste endereço. Com evt, todas as filas do evento. Contrato completo em docs/results-api.md.
 * @api-method GET
 * @api-method-description Somente leitura, dados públicos. Qualquer origem (CORS *). Cache público curto.
 * @api-param evt string optional Código do evento (ex.: 26BR)
 * @api-response 200 A lista de filas
 * @api-response 400 Parâmetro inválido ou desconhecido
 * @api-response 404 Evento inexistente
 * @api-response 429 Limite de requisições excedido
 */

require_once(__DIR__ . '/../../src/bootstrap.php');

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\FilasEndpoint;

Endpoint::serve(FilasEndpoint::PARAMS, [FilasEndpoint::class, 'handle']);
