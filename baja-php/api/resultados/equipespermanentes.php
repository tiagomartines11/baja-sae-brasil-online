<?php
/**
 * @api-endpoint
 * @api-summary Equipes permanentes: lista
 * @api-description As equipes do programa deste endereço que já estiveram em algum evento listado, por nome, com a escola, a cidade, em quantos eventos estiveram e o ano do último. Nenhum dado pessoal. Contrato completo em docs/results-api.md.
 * @api-method GET
 * @api-method-description Somente leitura, dados públicos. Qualquer origem (CORS *). Cache público de 5 minutos.
 * @api-response 200 As equipes, por nome
 * @api-response 400 Parâmetro desconhecido
 * @api-response 429 Limite de requisições excedido
 */

require_once(__DIR__ . '/../../src/bootstrap.php');

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EquipesPermanentesEndpoint;

Endpoint::serve(EquipesPermanentesEndpoint::PARAMS, [EquipesPermanentesEndpoint::class, 'handle']);
