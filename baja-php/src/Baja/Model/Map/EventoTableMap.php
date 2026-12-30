<?php

namespace Baja\Model\Map;

use Baja\Model\Evento;
use Baja\Model\EventoQuery;
use Propel\Runtime\Propel;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\InstancePoolTrait;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\DataFetcher\DataFetcherInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Map\RelationMap;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Map\TableMapTrait;


/**
 * This class defines the structure of the 'evento' table.
 *
 *
 *
 * This map class is used by Propel to do runtime db structure discovery.
 * For example, the createSelectSql() method checks the type of a given column used in an
 * ORDER BY clause to know whether it needs to apply SQL to make the ORDER BY case-insensitive
 * (i.e. if it's a text column type).
 */
class EventoTableMap extends TableMap
{
    use InstancePoolTrait;
    use TableMapTrait;

    /**
     * The (dot-path) name of this class
     */
    public const CLASS_NAME = 'Baja.Model.Map.EventoTableMap';

    /**
     * The default database name for this class
     */
    public const DATABASE_NAME = 'resultados';

    /**
     * The table name for this class
     */
    public const TABLE_NAME = 'evento';

    /**
     * The PHP name of this class (PascalCase)
     */
    public const TABLE_PHP_NAME = 'Evento';

    /**
     * The related Propel class for this table
     */
    public const OM_CLASS = '\\Baja\\Model\\Evento';

    /**
     * A class that can be returned by this tableMap
     */
    public const CLASS_DEFAULT = 'Baja.Model.Evento';

    /**
     * The total number of columns
     */
    public const NUM_COLUMNS = 20;

    /**
     * The number of lazy-loaded columns
     */
    public const NUM_LAZY_LOAD_COLUMNS = 0;

    /**
     * The number of columns to hydrate (NUM_COLUMNS - NUM_LAZY_LOAD_COLUMNS)
     */
    public const NUM_HYDRATE_COLUMNS = 20;

    /**
     * the column name for the evento_id field
     */
    public const COL_EVENTO_ID = 'evento.evento_id';

    /**
     * the column name for the titulo field
     */
    public const COL_TITULO = 'evento.titulo';

    /**
     * the column name for the nome field
     */
    public const COL_NOME = 'evento.nome';

    /**
     * the column name for the tipo field
     */
    public const COL_TIPO = 'evento.tipo';

    /**
     * the column name for the ano field
     */
    public const COL_ANO = 'evento.ano';

    /**
     * the column name for the menu field
     */
    public const COL_MENU = 'evento.menu';

    /**
     * the column name for the ativo field
     */
    public const COL_ATIVO = 'evento.ativo';

    /**
     * the column name for the finalizado field
     */
    public const COL_FINALIZADO = 'evento.finalizado';

    /**
     * the column name for the spoilers field
     */
    public const COL_SPOILERS = 'evento.spoilers';

    /**
     * the column name for the tem_certificado field
     */
    public const COL_TEM_CERTIFICADO = 'evento.tem_certificado';

    /**
     * the column name for the presidente field
     */
    public const COL_PRESIDENTE = 'evento.presidente';

    /**
     * the column name for the data field
     */
    public const COL_DATA = 'evento.data';

    /**
     * the column name for the data_inicio field
     */
    public const COL_DATA_INICIO = 'evento.data_inicio';

    /**
     * the column name for the data_fim field
     */
    public const COL_DATA_FIM = 'evento.data_fim';

    /**
     * the column name for the mandato_presidente field
     */
    public const COL_MANDATO_PRESIDENTE = 'evento.mandato_presidente';

    /**
     * the column name for the local field
     */
    public const COL_LOCAL = 'evento.local';

    /**
     * the column name for the em_andamento field
     */
    public const COL_EM_ANDAMENTO = 'evento.em_andamento';

    /**
     * the column name for the carga_horaria field
     */
    public const COL_CARGA_HORARIA = 'evento.carga_horaria';

    /**
     * the column name for the teste field
     */
    public const COL_TESTE = 'evento.teste';

    /**
     * the column name for the programa_id field
     */
    public const COL_PROGRAMA_ID = 'evento.programa_id';

    /**
     * The default string format for model objects of the related table
     */
    public const DEFAULT_STRING_FORMAT = 'YAML';

    /** The enumerated values for the tipo field */
    public const COL_TIPO_NACIONAL = 'Nacional';
    public const COL_TIPO_SUDESTE = 'Sudeste';
    public const COL_TIPO_NORDESTE = 'Nordeste';
    public const COL_TIPO_SUL = 'Sul';
    public const COL_TIPO_OUTRO = 'Outro';

    /**
     * holds an array of fieldnames
     *
     * first dimension keys are the type constants
     * e.g. self::$fieldNames[self::TYPE_PHPNAME][0] = 'Id'
     *
     * @var array<string, mixed>
     */
    protected static $fieldNames = [
        self::TYPE_PHPNAME       => ['EventoId', 'Titulo', 'Nome', 'Tipo', 'Ano', 'Menu', 'Ativo', 'Finalizado', 'Spoilers', 'TemCertificado', 'Presidente', 'Data', 'DataInicio', 'DataFim', 'MandatoPresidente', 'Local', 'EmAndamento', 'CargaHoraria', 'Teste', 'ProgramaId', ],
        self::TYPE_CAMELNAME     => ['eventoId', 'titulo', 'nome', 'tipo', 'ano', 'menu', 'ativo', 'finalizado', 'spoilers', 'temCertificado', 'presidente', 'data', 'dataInicio', 'dataFim', 'mandatoPresidente', 'local', 'emAndamento', 'cargaHoraria', 'teste', 'programaId', ],
        self::TYPE_COLNAME       => [EventoTableMap::COL_EVENTO_ID, EventoTableMap::COL_TITULO, EventoTableMap::COL_NOME, EventoTableMap::COL_TIPO, EventoTableMap::COL_ANO, EventoTableMap::COL_MENU, EventoTableMap::COL_ATIVO, EventoTableMap::COL_FINALIZADO, EventoTableMap::COL_SPOILERS, EventoTableMap::COL_TEM_CERTIFICADO, EventoTableMap::COL_PRESIDENTE, EventoTableMap::COL_DATA, EventoTableMap::COL_DATA_INICIO, EventoTableMap::COL_DATA_FIM, EventoTableMap::COL_MANDATO_PRESIDENTE, EventoTableMap::COL_LOCAL, EventoTableMap::COL_EM_ANDAMENTO, EventoTableMap::COL_CARGA_HORARIA, EventoTableMap::COL_TESTE, EventoTableMap::COL_PROGRAMA_ID, ],
        self::TYPE_FIELDNAME     => ['evento_id', 'titulo', 'nome', 'tipo', 'ano', 'menu', 'ativo', 'finalizado', 'spoilers', 'tem_certificado', 'presidente', 'data', 'data_inicio', 'data_fim', 'mandato_presidente', 'local', 'em_andamento', 'carga_horaria', 'teste', 'programa_id', ],
        self::TYPE_NUM           => [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, ]
    ];

    /**
     * holds an array of keys for quick access to the fieldnames array
     *
     * first dimension keys are the type constants
     * e.g. self::$fieldKeys[self::TYPE_PHPNAME]['Id'] = 0
     *
     * @var array<string, mixed>
     */
    protected static $fieldKeys = [
        self::TYPE_PHPNAME       => ['EventoId' => 0, 'Titulo' => 1, 'Nome' => 2, 'Tipo' => 3, 'Ano' => 4, 'Menu' => 5, 'Ativo' => 6, 'Finalizado' => 7, 'Spoilers' => 8, 'TemCertificado' => 9, 'Presidente' => 10, 'Data' => 11, 'DataInicio' => 12, 'DataFim' => 13, 'MandatoPresidente' => 14, 'Local' => 15, 'EmAndamento' => 16, 'CargaHoraria' => 17, 'Teste' => 18, 'ProgramaId' => 19, ],
        self::TYPE_CAMELNAME     => ['eventoId' => 0, 'titulo' => 1, 'nome' => 2, 'tipo' => 3, 'ano' => 4, 'menu' => 5, 'ativo' => 6, 'finalizado' => 7, 'spoilers' => 8, 'temCertificado' => 9, 'presidente' => 10, 'data' => 11, 'dataInicio' => 12, 'dataFim' => 13, 'mandatoPresidente' => 14, 'local' => 15, 'emAndamento' => 16, 'cargaHoraria' => 17, 'teste' => 18, 'programaId' => 19, ],
        self::TYPE_COLNAME       => [EventoTableMap::COL_EVENTO_ID => 0, EventoTableMap::COL_TITULO => 1, EventoTableMap::COL_NOME => 2, EventoTableMap::COL_TIPO => 3, EventoTableMap::COL_ANO => 4, EventoTableMap::COL_MENU => 5, EventoTableMap::COL_ATIVO => 6, EventoTableMap::COL_FINALIZADO => 7, EventoTableMap::COL_SPOILERS => 8, EventoTableMap::COL_TEM_CERTIFICADO => 9, EventoTableMap::COL_PRESIDENTE => 10, EventoTableMap::COL_DATA => 11, EventoTableMap::COL_DATA_INICIO => 12, EventoTableMap::COL_DATA_FIM => 13, EventoTableMap::COL_MANDATO_PRESIDENTE => 14, EventoTableMap::COL_LOCAL => 15, EventoTableMap::COL_EM_ANDAMENTO => 16, EventoTableMap::COL_CARGA_HORARIA => 17, EventoTableMap::COL_TESTE => 18, EventoTableMap::COL_PROGRAMA_ID => 19, ],
        self::TYPE_FIELDNAME     => ['evento_id' => 0, 'titulo' => 1, 'nome' => 2, 'tipo' => 3, 'ano' => 4, 'menu' => 5, 'ativo' => 6, 'finalizado' => 7, 'spoilers' => 8, 'tem_certificado' => 9, 'presidente' => 10, 'data' => 11, 'data_inicio' => 12, 'data_fim' => 13, 'mandato_presidente' => 14, 'local' => 15, 'em_andamento' => 16, 'carga_horaria' => 17, 'teste' => 18, 'programa_id' => 19, ],
        self::TYPE_NUM           => [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, ]
    ];

    /**
     * Holds a list of column names and their normalized version.
     *
     * @var array<string>
     */
    protected $normalizedColumnNameMap = [
        'EventoId' => 'EVENTO_ID',
        'Evento.EventoId' => 'EVENTO_ID',
        'eventoId' => 'EVENTO_ID',
        'evento.eventoId' => 'EVENTO_ID',
        'EventoTableMap::COL_EVENTO_ID' => 'EVENTO_ID',
        'COL_EVENTO_ID' => 'EVENTO_ID',
        'evento_id' => 'EVENTO_ID',
        'evento.evento_id' => 'EVENTO_ID',
        'Titulo' => 'TITULO',
        'Evento.Titulo' => 'TITULO',
        'titulo' => 'TITULO',
        'evento.titulo' => 'TITULO',
        'EventoTableMap::COL_TITULO' => 'TITULO',
        'COL_TITULO' => 'TITULO',
        'Nome' => 'NOME',
        'Evento.Nome' => 'NOME',
        'nome' => 'NOME',
        'evento.nome' => 'NOME',
        'EventoTableMap::COL_NOME' => 'NOME',
        'COL_NOME' => 'NOME',
        'Tipo' => 'TIPO',
        'Evento.Tipo' => 'TIPO',
        'tipo' => 'TIPO',
        'evento.tipo' => 'TIPO',
        'EventoTableMap::COL_TIPO' => 'TIPO',
        'COL_TIPO' => 'TIPO',
        'Ano' => 'ANO',
        'Evento.Ano' => 'ANO',
        'ano' => 'ANO',
        'evento.ano' => 'ANO',
        'EventoTableMap::COL_ANO' => 'ANO',
        'COL_ANO' => 'ANO',
        'Menu' => 'MENU',
        'Evento.Menu' => 'MENU',
        'menu' => 'MENU',
        'evento.menu' => 'MENU',
        'EventoTableMap::COL_MENU' => 'MENU',
        'COL_MENU' => 'MENU',
        'Ativo' => 'ATIVO',
        'Evento.Ativo' => 'ATIVO',
        'ativo' => 'ATIVO',
        'evento.ativo' => 'ATIVO',
        'EventoTableMap::COL_ATIVO' => 'ATIVO',
        'COL_ATIVO' => 'ATIVO',
        'Finalizado' => 'FINALIZADO',
        'Evento.Finalizado' => 'FINALIZADO',
        'finalizado' => 'FINALIZADO',
        'evento.finalizado' => 'FINALIZADO',
        'EventoTableMap::COL_FINALIZADO' => 'FINALIZADO',
        'COL_FINALIZADO' => 'FINALIZADO',
        'Spoilers' => 'SPOILERS',
        'Evento.Spoilers' => 'SPOILERS',
        'spoilers' => 'SPOILERS',
        'evento.spoilers' => 'SPOILERS',
        'EventoTableMap::COL_SPOILERS' => 'SPOILERS',
        'COL_SPOILERS' => 'SPOILERS',
        'TemCertificado' => 'TEM_CERTIFICADO',
        'Evento.TemCertificado' => 'TEM_CERTIFICADO',
        'temCertificado' => 'TEM_CERTIFICADO',
        'evento.temCertificado' => 'TEM_CERTIFICADO',
        'EventoTableMap::COL_TEM_CERTIFICADO' => 'TEM_CERTIFICADO',
        'COL_TEM_CERTIFICADO' => 'TEM_CERTIFICADO',
        'tem_certificado' => 'TEM_CERTIFICADO',
        'evento.tem_certificado' => 'TEM_CERTIFICADO',
        'Presidente' => 'PRESIDENTE',
        'Evento.Presidente' => 'PRESIDENTE',
        'presidente' => 'PRESIDENTE',
        'evento.presidente' => 'PRESIDENTE',
        'EventoTableMap::COL_PRESIDENTE' => 'PRESIDENTE',
        'COL_PRESIDENTE' => 'PRESIDENTE',
        'Data' => 'DATA',
        'Evento.Data' => 'DATA',
        'data' => 'DATA',
        'evento.data' => 'DATA',
        'EventoTableMap::COL_DATA' => 'DATA',
        'COL_DATA' => 'DATA',
        'DataInicio' => 'DATA_INICIO',
        'Evento.DataInicio' => 'DATA_INICIO',
        'dataInicio' => 'DATA_INICIO',
        'evento.dataInicio' => 'DATA_INICIO',
        'EventoTableMap::COL_DATA_INICIO' => 'DATA_INICIO',
        'COL_DATA_INICIO' => 'DATA_INICIO',
        'data_inicio' => 'DATA_INICIO',
        'evento.data_inicio' => 'DATA_INICIO',
        'DataFim' => 'DATA_FIM',
        'Evento.DataFim' => 'DATA_FIM',
        'dataFim' => 'DATA_FIM',
        'evento.dataFim' => 'DATA_FIM',
        'EventoTableMap::COL_DATA_FIM' => 'DATA_FIM',
        'COL_DATA_FIM' => 'DATA_FIM',
        'data_fim' => 'DATA_FIM',
        'evento.data_fim' => 'DATA_FIM',
        'MandatoPresidente' => 'MANDATO_PRESIDENTE',
        'Evento.MandatoPresidente' => 'MANDATO_PRESIDENTE',
        'mandatoPresidente' => 'MANDATO_PRESIDENTE',
        'evento.mandatoPresidente' => 'MANDATO_PRESIDENTE',
        'EventoTableMap::COL_MANDATO_PRESIDENTE' => 'MANDATO_PRESIDENTE',
        'COL_MANDATO_PRESIDENTE' => 'MANDATO_PRESIDENTE',
        'mandato_presidente' => 'MANDATO_PRESIDENTE',
        'evento.mandato_presidente' => 'MANDATO_PRESIDENTE',
        'Local' => 'LOCAL',
        'Evento.Local' => 'LOCAL',
        'local' => 'LOCAL',
        'evento.local' => 'LOCAL',
        'EventoTableMap::COL_LOCAL' => 'LOCAL',
        'COL_LOCAL' => 'LOCAL',
        'EmAndamento' => 'EM_ANDAMENTO',
        'Evento.EmAndamento' => 'EM_ANDAMENTO',
        'emAndamento' => 'EM_ANDAMENTO',
        'evento.emAndamento' => 'EM_ANDAMENTO',
        'EventoTableMap::COL_EM_ANDAMENTO' => 'EM_ANDAMENTO',
        'COL_EM_ANDAMENTO' => 'EM_ANDAMENTO',
        'em_andamento' => 'EM_ANDAMENTO',
        'evento.em_andamento' => 'EM_ANDAMENTO',
        'CargaHoraria' => 'CARGA_HORARIA',
        'Evento.CargaHoraria' => 'CARGA_HORARIA',
        'cargaHoraria' => 'CARGA_HORARIA',
        'evento.cargaHoraria' => 'CARGA_HORARIA',
        'EventoTableMap::COL_CARGA_HORARIA' => 'CARGA_HORARIA',
        'COL_CARGA_HORARIA' => 'CARGA_HORARIA',
        'carga_horaria' => 'CARGA_HORARIA',
        'evento.carga_horaria' => 'CARGA_HORARIA',
        'Teste' => 'TESTE',
        'Evento.Teste' => 'TESTE',
        'teste' => 'TESTE',
        'evento.teste' => 'TESTE',
        'EventoTableMap::COL_TESTE' => 'TESTE',
        'COL_TESTE' => 'TESTE',
        'ProgramaId' => 'PROGRAMA_ID',
        'Evento.ProgramaId' => 'PROGRAMA_ID',
        'programaId' => 'PROGRAMA_ID',
        'evento.programaId' => 'PROGRAMA_ID',
        'EventoTableMap::COL_PROGRAMA_ID' => 'PROGRAMA_ID',
        'COL_PROGRAMA_ID' => 'PROGRAMA_ID',
        'programa_id' => 'PROGRAMA_ID',
        'evento.programa_id' => 'PROGRAMA_ID',
    ];

    /**
     * The enumerated values for this table
     *
     * @var array<string, array<string>>
     */
    protected static $enumValueSets = [
                EventoTableMap::COL_TIPO => [
                            self::COL_TIPO_NACIONAL,
            self::COL_TIPO_SUDESTE,
            self::COL_TIPO_NORDESTE,
            self::COL_TIPO_SUL,
            self::COL_TIPO_OUTRO,
        ],
    ];

    /**
     * Gets the list of values for all ENUM and SET columns
     * @return array
     */
    public static function getValueSets(): array
    {
      return static::$enumValueSets;
    }

    /**
     * Gets the list of values for an ENUM or SET column
     * @param string $colname
     * @return array list of possible values for the column
     */
    public static function getValueSet(string $colname): array
    {
        $valueSets = self::getValueSets();

        return $valueSets[$colname];
    }

    /**
     * Initialize the table attributes and columns
     * Relations are not initialized by this method since they are lazy loaded
     *
     * @return void
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function initialize(): void
    {
        // attributes
        $this->setName('evento');
        $this->setPhpName('Evento');
        $this->setIdentifierQuoting(false);
        $this->setClassName('\\Baja\\Model\\Evento');
        $this->setPackage('Baja.Model');
        $this->setUseIdGenerator(false);
        // columns
        $this->addPrimaryKey('evento_id', 'EventoId', 'CHAR', true, 4, null);
        $this->addColumn('titulo', 'Titulo', 'VARCHAR', false, 100, null);
        $this->addColumn('nome', 'Nome', 'VARCHAR', false, 120, null);
        $this->addColumn('tipo', 'Tipo', 'ENUM', false, null, null);
        $this->getColumn('tipo')->setValueSet(array (
  0 => 'Nacional',
  1 => 'Sudeste',
  2 => 'Nordeste',
  3 => 'Sul',
  4 => 'Outro',
));
        $this->addColumn('ano', 'Ano', 'INTEGER', false, 4, null);
        $this->addColumn('menu', 'Menu', 'LONGVARCHAR', false, null, null);
        $this->addColumn('ativo', 'Ativo', 'BOOLEAN', true, 1, true);
        $this->addColumn('finalizado', 'Finalizado', 'BOOLEAN', true, 1, false);
        $this->addColumn('spoilers', 'Spoilers', 'BOOLEAN', true, 1, false);
        $this->addColumn('tem_certificado', 'TemCertificado', 'BOOLEAN', true, 1, false);
        $this->addColumn('presidente', 'Presidente', 'VARCHAR', false, 45, null);
        $this->addColumn('data', 'Data', 'VARCHAR', false, 100, null);
        $this->addColumn('data_inicio', 'DataInicio', 'DATE', false, null, null);
        $this->addColumn('data_fim', 'DataFim', 'DATE', false, null, null);
        $this->addColumn('mandato_presidente', 'MandatoPresidente', 'VARCHAR', false, 9, null);
        $this->addColumn('local', 'Local', 'VARCHAR', false, 120, null);
        $this->addColumn('em_andamento', 'EmAndamento', 'BOOLEAN', true, 1, false);
        $this->addColumn('carga_horaria', 'CargaHoraria', 'INTEGER', false, 4, null);
        $this->addColumn('teste', 'Teste', 'BOOLEAN', true, 1, false);
        $this->addForeignKey('programa_id', 'ProgramaId', 'VARCHAR', 'programa', 'programa_id', true, 16, null);
    }

    /**
     * Build the RelationMap objects for this table relationships
     *
     * @return void
     */
    public function buildRelations(): void
    {
        $this->addRelation('Programa', '\\Baja\\Model\\Programa', RelationMap::MANY_TO_ONE, array (
  0 =>
  array (
    0 => ':programa_id',
    1 => ':programa_id',
  ),
), 'RESTRICT', 'CASCADE', null, false);
        $this->addRelation('Equipe', '\\Baja\\Model\\Equipe', RelationMap::ONE_TO_MANY, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
), 'CASCADE', 'CASCADE', 'Equipes', false);
        $this->addRelation('Participante', '\\Baja\\Model\\Participante', RelationMap::ONE_TO_MANY, array (
  0 =>
  array (
    0 => ':evento',
    1 => ':evento_id',
  ),
), 'CASCADE', 'CASCADE', 'Participantes', false);
        $this->addRelation('Prova', '\\Baja\\Model\\Prova', RelationMap::ONE_TO_MANY, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
), 'CASCADE', 'CASCADE', 'Provas', false);
        $this->addRelation('Resultado', '\\Baja\\Model\\Resultado', RelationMap::ONE_TO_MANY, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
), 'CASCADE', 'CASCADE', 'Resultados', false);
        $this->addRelation('Fila', '\\Baja\\Model\\Fila', RelationMap::ONE_TO_MANY, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
), 'CASCADE', 'CASCADE', 'Filas', false);
        $this->addRelation('Premiacao', '\\Baja\\Model\\Premiacao', RelationMap::ONE_TO_MANY, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
), 'CASCADE', 'CASCADE', 'Premiacaos', false);
        $this->addRelation('Timer', '\\Baja\\Model\\Timer', RelationMap::ONE_TO_MANY, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
), 'CASCADE', 'CASCADE', 'Timers', false);
        $this->addRelation('Senha', '\\Baja\\Model\\Senha', RelationMap::ONE_TO_MANY, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
), 'CASCADE', 'CASCADE', 'Senhas', false);
    }

    /**
     * Method to invalidate the instance pool of all tables related to evento     * by a foreign key with ON DELETE CASCADE
     */
    public static function clearRelatedInstancePool(): void
    {
        // Invalidate objects in related instance pools,
        // since one or more of them may be deleted by ON DELETE CASCADE/SETNULL rule.
        EquipeTableMap::clearInstancePool();
        ParticipanteTableMap::clearInstancePool();
        ProvaTableMap::clearInstancePool();
        ResultadoTableMap::clearInstancePool();
        FilaTableMap::clearInstancePool();
        PremiacaoTableMap::clearInstancePool();
        TimerTableMap::clearInstancePool();
        SenhaTableMap::clearInstancePool();
    }

    /**
     * Retrieves a string version of the primary key from the DB resultset row that can be used to uniquely identify a row in this table.
     *
     * For tables with a single-column primary key, that simple pkey value will be returned.  For tables with
     * a multi-column primary key, a serialize()d version of the primary key will be returned.
     *
     * @param array $row Resultset row.
     * @param int $offset The 0-based offset for reading from the resultset row.
     * @param string $indexType One of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                           TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM
     *
     * @return string|null The primary key hash of the row
     */
    public static function getPrimaryKeyHashFromRow(array $row, int $offset = 0, string $indexType = TableMap::TYPE_NUM): ?string
    {
        // If the PK cannot be derived from the row, return NULL.
        if ($row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)] === null) {
            return null;
        }

        return null === $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)] || is_scalar($row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)]) || is_callable([$row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)], '__toString']) ? (string) $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)] : $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)];
    }

    /**
     * Retrieves the primary key from the DB resultset row
     * For tables with a single-column primary key, that simple pkey value will be returned.  For tables with
     * a multi-column primary key, an array of the primary key columns will be returned.
     *
     * @param array $row Resultset row.
     * @param int $offset The 0-based offset for reading from the resultset row.
     * @param string $indexType One of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                           TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM
     *
     * @return mixed The primary key of the row
     */
    public static function getPrimaryKeyFromRow(array $row, int $offset = 0, string $indexType = TableMap::TYPE_NUM)
    {
        return (string) $row[
            $indexType == TableMap::TYPE_NUM
                ? 0 + $offset
                : self::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)
        ];
    }

    /**
     * The class that the tableMap will make instances of.
     *
     * If $withPrefix is true, the returned path
     * uses a dot-path notation which is translated into a path
     * relative to a location on the PHP include_path.
     * (e.g. path.to.MyClass -> 'path/to/MyClass.php')
     *
     * @param bool $withPrefix Whether to return the path with the class name
     * @return string path.to.ClassName
     */
    public static function getOMClass(bool $withPrefix = true): string
    {
        return $withPrefix ? EventoTableMap::CLASS_DEFAULT : EventoTableMap::OM_CLASS;
    }

    /**
     * Populates an object of the default type or an object that inherit from the default.
     *
     * @param array $row Row returned by DataFetcher->fetch().
     * @param int $offset The 0-based offset for reading from the resultset row.
     * @param string $indexType The index type of $row. Mostly DataFetcher->getIndexType().
                                 One of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                           TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     * @return array (Evento object, last column rank)
     */
    public static function populateObject(array $row, int $offset = 0, string $indexType = TableMap::TYPE_NUM): array
    {
        $key = EventoTableMap::getPrimaryKeyHashFromRow($row, $offset, $indexType);
        if (null !== ($obj = EventoTableMap::getInstanceFromPool($key))) {
            // We no longer rehydrate the object, since this can cause data loss.
            // See http://www.propelorm.org/ticket/509
            // $obj->hydrate($row, $offset, true); // rehydrate
            $col = $offset + EventoTableMap::NUM_HYDRATE_COLUMNS;
        } else {
            $cls = EventoTableMap::OM_CLASS;
            /** @var Evento $obj */
            $obj = new $cls();
            $col = $obj->hydrate($row, $offset, false, $indexType);
            EventoTableMap::addInstanceToPool($obj, $key);
        }

        return [$obj, $col];
    }

    /**
     * The returned array will contain objects of the default type or
     * objects that inherit from the default.
     *
     * @param DataFetcherInterface $dataFetcher
     * @return array<object>
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     */
    public static function populateObjects(DataFetcherInterface $dataFetcher): array
    {
        $results = [];

        // set the class once to avoid overhead in the loop
        $cls = static::getOMClass(false);
        // populate the object(s)
        while ($row = $dataFetcher->fetch()) {
            $key = EventoTableMap::getPrimaryKeyHashFromRow($row, 0, $dataFetcher->getIndexType());
            if (null !== ($obj = EventoTableMap::getInstanceFromPool($key))) {
                // We no longer rehydrate the object, since this can cause data loss.
                // See http://www.propelorm.org/ticket/509
                // $obj->hydrate($row, 0, true); // rehydrate
                $results[] = $obj;
            } else {
                /** @var Evento $obj */
                $obj = new $cls();
                $obj->hydrate($row);
                $results[] = $obj;
                EventoTableMap::addInstanceToPool($obj, $key);
            } // if key exists
        }

        return $results;
    }
    /**
     * Add all the columns needed to create a new object.
     *
     * Note: any columns that were marked with lazyLoad="true" in the
     * XML schema will not be added to the select list and only loaded
     * on demand.
     *
     * @param Criteria $criteria Object containing the columns to add.
     * @param string|null $alias Optional table alias
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     * @return void
     */
    public static function addSelectColumns(Criteria $criteria, ?string $alias = null): void
    {
        if (null === $alias) {
            $criteria->addSelectColumn(EventoTableMap::COL_EVENTO_ID);
            $criteria->addSelectColumn(EventoTableMap::COL_TITULO);
            $criteria->addSelectColumn(EventoTableMap::COL_NOME);
            $criteria->addSelectColumn(EventoTableMap::COL_TIPO);
            $criteria->addSelectColumn(EventoTableMap::COL_ANO);
            $criteria->addSelectColumn(EventoTableMap::COL_MENU);
            $criteria->addSelectColumn(EventoTableMap::COL_ATIVO);
            $criteria->addSelectColumn(EventoTableMap::COL_FINALIZADO);
            $criteria->addSelectColumn(EventoTableMap::COL_SPOILERS);
            $criteria->addSelectColumn(EventoTableMap::COL_TEM_CERTIFICADO);
            $criteria->addSelectColumn(EventoTableMap::COL_PRESIDENTE);
            $criteria->addSelectColumn(EventoTableMap::COL_DATA);
            $criteria->addSelectColumn(EventoTableMap::COL_DATA_INICIO);
            $criteria->addSelectColumn(EventoTableMap::COL_DATA_FIM);
            $criteria->addSelectColumn(EventoTableMap::COL_MANDATO_PRESIDENTE);
            $criteria->addSelectColumn(EventoTableMap::COL_LOCAL);
            $criteria->addSelectColumn(EventoTableMap::COL_EM_ANDAMENTO);
            $criteria->addSelectColumn(EventoTableMap::COL_CARGA_HORARIA);
            $criteria->addSelectColumn(EventoTableMap::COL_TESTE);
            $criteria->addSelectColumn(EventoTableMap::COL_PROGRAMA_ID);
        } else {
            $criteria->addSelectColumn($alias . '.evento_id');
            $criteria->addSelectColumn($alias . '.titulo');
            $criteria->addSelectColumn($alias . '.nome');
            $criteria->addSelectColumn($alias . '.tipo');
            $criteria->addSelectColumn($alias . '.ano');
            $criteria->addSelectColumn($alias . '.menu');
            $criteria->addSelectColumn($alias . '.ativo');
            $criteria->addSelectColumn($alias . '.finalizado');
            $criteria->addSelectColumn($alias . '.spoilers');
            $criteria->addSelectColumn($alias . '.tem_certificado');
            $criteria->addSelectColumn($alias . '.presidente');
            $criteria->addSelectColumn($alias . '.data');
            $criteria->addSelectColumn($alias . '.data_inicio');
            $criteria->addSelectColumn($alias . '.data_fim');
            $criteria->addSelectColumn($alias . '.mandato_presidente');
            $criteria->addSelectColumn($alias . '.local');
            $criteria->addSelectColumn($alias . '.em_andamento');
            $criteria->addSelectColumn($alias . '.carga_horaria');
            $criteria->addSelectColumn($alias . '.teste');
            $criteria->addSelectColumn($alias . '.programa_id');
        }
    }

    /**
     * Remove all the columns needed to create a new object.
     *
     * Note: any columns that were marked with lazyLoad="true" in the
     * XML schema will not be removed as they are only loaded on demand.
     *
     * @param Criteria $criteria Object containing the columns to remove.
     * @param string|null $alias Optional table alias
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     * @return void
     */
    public static function removeSelectColumns(Criteria $criteria, ?string $alias = null): void
    {
        if (null === $alias) {
            $criteria->removeSelectColumn(EventoTableMap::COL_EVENTO_ID);
            $criteria->removeSelectColumn(EventoTableMap::COL_TITULO);
            $criteria->removeSelectColumn(EventoTableMap::COL_NOME);
            $criteria->removeSelectColumn(EventoTableMap::COL_TIPO);
            $criteria->removeSelectColumn(EventoTableMap::COL_ANO);
            $criteria->removeSelectColumn(EventoTableMap::COL_MENU);
            $criteria->removeSelectColumn(EventoTableMap::COL_ATIVO);
            $criteria->removeSelectColumn(EventoTableMap::COL_FINALIZADO);
            $criteria->removeSelectColumn(EventoTableMap::COL_SPOILERS);
            $criteria->removeSelectColumn(EventoTableMap::COL_TEM_CERTIFICADO);
            $criteria->removeSelectColumn(EventoTableMap::COL_PRESIDENTE);
            $criteria->removeSelectColumn(EventoTableMap::COL_DATA);
            $criteria->removeSelectColumn(EventoTableMap::COL_DATA_INICIO);
            $criteria->removeSelectColumn(EventoTableMap::COL_DATA_FIM);
            $criteria->removeSelectColumn(EventoTableMap::COL_MANDATO_PRESIDENTE);
            $criteria->removeSelectColumn(EventoTableMap::COL_LOCAL);
            $criteria->removeSelectColumn(EventoTableMap::COL_EM_ANDAMENTO);
            $criteria->removeSelectColumn(EventoTableMap::COL_CARGA_HORARIA);
            $criteria->removeSelectColumn(EventoTableMap::COL_TESTE);
            $criteria->removeSelectColumn(EventoTableMap::COL_PROGRAMA_ID);
        } else {
            $criteria->removeSelectColumn($alias . '.evento_id');
            $criteria->removeSelectColumn($alias . '.titulo');
            $criteria->removeSelectColumn($alias . '.nome');
            $criteria->removeSelectColumn($alias . '.tipo');
            $criteria->removeSelectColumn($alias . '.ano');
            $criteria->removeSelectColumn($alias . '.menu');
            $criteria->removeSelectColumn($alias . '.ativo');
            $criteria->removeSelectColumn($alias . '.finalizado');
            $criteria->removeSelectColumn($alias . '.spoilers');
            $criteria->removeSelectColumn($alias . '.tem_certificado');
            $criteria->removeSelectColumn($alias . '.presidente');
            $criteria->removeSelectColumn($alias . '.data');
            $criteria->removeSelectColumn($alias . '.data_inicio');
            $criteria->removeSelectColumn($alias . '.data_fim');
            $criteria->removeSelectColumn($alias . '.mandato_presidente');
            $criteria->removeSelectColumn($alias . '.local');
            $criteria->removeSelectColumn($alias . '.em_andamento');
            $criteria->removeSelectColumn($alias . '.carga_horaria');
            $criteria->removeSelectColumn($alias . '.teste');
            $criteria->removeSelectColumn($alias . '.programa_id');
        }
    }

    /**
     * Returns the TableMap related to this object.
     * This method is not needed for general use but a specific application could have a need.
     * @return TableMap
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     */
    public static function getTableMap(): TableMap
    {
        return Propel::getServiceContainer()->getDatabaseMap(EventoTableMap::DATABASE_NAME)->getTable(EventoTableMap::TABLE_NAME);
    }

    /**
     * Performs a DELETE on the database, given a Evento or Criteria object OR a primary key value.
     *
     * @param mixed $values Criteria or Evento object or primary key or array of primary keys
     *              which is used to create the DELETE statement
     * @param ConnectionInterface $con the connection to use
     * @return int The number of affected rows (if supported by underlying database driver).  This includes CASCADE-related rows
     *                         if supported by native driver or if emulated using Propel.
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     */
     public static function doDelete($values, ?ConnectionInterface $con = null): int
     {
        if (null === $con) {
            $con = Propel::getServiceContainer()->getWriteConnection(EventoTableMap::DATABASE_NAME);
        }

        if ($values instanceof Criteria) {
            // rename for clarity
            $criteria = $values;
        } elseif ($values instanceof \Baja\Model\Evento) { // it's a model object
            // create criteria based on pk values
            $criteria = $values->buildPkeyCriteria();
        } else { // it's a primary key, or an array of pks
            $criteria = new Criteria(EventoTableMap::DATABASE_NAME);
            $criteria->add(EventoTableMap::COL_EVENTO_ID, (array) $values, Criteria::IN);
        }

        $query = EventoQuery::create()->mergeWith($criteria);

        if ($values instanceof Criteria) {
            EventoTableMap::clearInstancePool();
        } elseif (!is_object($values)) { // it's a primary key, or an array of pks
            foreach ((array) $values as $singleval) {
                EventoTableMap::removeInstanceFromPool($singleval);
            }
        }

        return $query->delete($con);
    }

    /**
     * Deletes all rows from the evento table.
     *
     * @param ConnectionInterface $con the connection to use
     * @return int The number of affected rows (if supported by underlying database driver).
     */
    public static function doDeleteAll(?ConnectionInterface $con = null): int
    {
        return EventoQuery::create()->doDeleteAll($con);
    }

    /**
     * Performs an INSERT on the database, given a Evento or Criteria object.
     *
     * @param mixed $criteria Criteria or Evento object containing data that is used to create the INSERT statement.
     * @param ConnectionInterface $con the ConnectionInterface connection to use
     * @return mixed The new primary key.
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     */
    public static function doInsert($criteria, ?ConnectionInterface $con = null)
    {
        if (null === $con) {
            $con = Propel::getServiceContainer()->getWriteConnection(EventoTableMap::DATABASE_NAME);
        }

        if ($criteria instanceof Criteria) {
            $criteria = clone $criteria; // rename for clarity
        } else {
            $criteria = $criteria->buildCriteria(); // build Criteria from Evento object
        }


        // Set the correct dbName
        $query = EventoQuery::create()->mergeWith($criteria);

        // use transaction because $criteria could contain info
        // for more than one table (I guess, conceivably)
        return $con->transaction(function () use ($con, $query) {
            return $query->doInsert($con);
        });
    }

}
