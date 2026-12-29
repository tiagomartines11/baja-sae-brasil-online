<?php
/**
 * @api-endpoint
 * @api-summary Uma equipe permanente
 * @api-description A equipe, a escola dela, e cada evento listado em que ela esteve, do mais recente ao mais antigo, com os carros que levou. Nenhum dado pessoal. Contrato completo em docs/results-api.md.
 * @api-method GET
 * @api-method-description Somente leitura, dados públicos. Qualquer origem (CORS *). Cache público de 5 minutos.
 * @api-param id string Número da equipe permanente, ex. 12 (obrigatório)
 * @api-response 200 A equipe e os eventos
 * @api-response 400 Parâmetro desconhecido, repetido ou inválido
 * @api-response 404 Equipe não encontrada neste programa
 * @api-response 429 Limite de requisições excedido
 */

require_once(__DIR__ . '/../../src/bootstrap.php');

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EquipePermanenteEndpoint;

Endpoint::serve(EquipePermanenteEndpoint::PARAMS, [EquipePermanenteEndpoint::class, 'handle']);
