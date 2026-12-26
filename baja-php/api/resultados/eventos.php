<?php
/**
 * @api-endpoint
 * @api-summary Eventos: lista dos eventos
 * @api-description Os eventos listados no site de resultados do programa deste endereço (Baja SAE BRASIL, com as regionais), do mais recente ao mais antigo, com as mesmas informações e o mesmo estado que evento.php e o endereço dele. Eventos do tipo "Outro" não são listados. Contrato completo em docs/results-api.md.
 * @api-method GET
 * @api-method-description Somente leitura, dados públicos. Qualquer origem (CORS *). Cache público curto enquanto algum evento listado não terminou, longo depois.
 * @api-response 200 A lista de eventos
 * @api-response 400 Parâmetro desconhecido
 * @api-response 429 Limite de requisições excedido
 */

require_once(__DIR__ . '/../../src/bootstrap.php');

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EventosEndpoint;

Endpoint::serve(EventosEndpoint::PARAMS, [EventosEndpoint::class, 'handle']);
