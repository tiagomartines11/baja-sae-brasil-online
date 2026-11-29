<?php

namespace Baja\Model\Map;

use Baja\Model\CertificadoLoteCorrecao;
use Baja\Model\CertificadoLoteCorrecaoQuery;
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
 * This class defines the structure of the 'certificado_lote_correcao' table.
 *
 *
 *
 * This map class is used by Propel to do runtime db structure discovery.
 * For example, the createSelectSql() method checks the type of a given column used in an
 * ORDER BY clause to know whether it needs to apply SQL to make the ORDER BY case-insensitive
 * (i.e. if it's a text column type).
 */
class CertificadoLoteCorrecaoTableMap extends TableMap
{
    use InstancePoolTrait;
    use TableMapTrait;

    /**
     * The (dot-path) name of this class
     */
    public const CLASS_NAME = 'Baja.Model.Map.CertificadoLoteCorrecaoTableMap';

    /**
     * The default database name for this class
     */
    public const DATABASE_NAME = 'resultados';

    /**
     * The table name for this class
     */
    public const TABLE_NAME = 'certificado_lote_correcao';

    /**
     * The PHP name of this class (PascalCase)
     */
    public const TABLE_PHP_NAME = 'CertificadoLoteCorrecao';

    /**
     * The related Propel class for this table
     */
    public const OM_CLASS = '\\Baja\\Model\\CertificadoLoteCorrecao';

    /**
     * A class that can be returned by this tableMap
     */
    public const CLASS_DEFAULT = 'Baja.Model.CertificadoLoteCorrecao';

    /**
     * The total number of columns
     */
    public const NUM_COLUMNS = 7;

    /**
     * The number of lazy-loaded columns
     */
    public const NUM_LAZY_LOAD_COLUMNS = 0;

    /**
     * The number of columns to hydrate (NUM_COLUMNS - NUM_LAZY_LOAD_COLUMNS)
     */
    public const NUM_HYDRATE_COLUMNS = 7;

    /**
     * the column name for the correcao_id field
     */
    public const COL_CORRECAO_ID = 'certificado_lote_correcao.correcao_id';

    /**
     * the column name for the lote_id field
     */
    public const COL_LOTE_ID = 'certificado_lote_correcao.lote_id';

    /**
     * the column name for the documento_original field
     */
    public const COL_DOCUMENTO_ORIGINAL = 'certificado_lote_correcao.documento_original';

    /**
     * the column name for the cpf_corrigido field
     */
    public const COL_CPF_CORRIGIDO = 'certificado_lote_correcao.cpf_corrigido';

    /**
     * the column name for the linhas field
     */
    public const COL_LINHAS = 'certificado_lote_correcao.linhas';

    /**
     * the column name for the criado_por field
     */
    public const COL_CRIADO_POR = 'certificado_lote_correcao.criado_por';

    /**
     * the column name for the criado_em field
     */
    public const COL_CRIADO_EM = 'certificado_lote_correcao.criado_em';

    /**
     * The default string format for model objects of the related table
     */
    public const DEFAULT_STRING_FORMAT = 'YAML';

    /**
     * holds an array of fieldnames
     *
     * first dimension keys are the type constants
     * e.g. self::$fieldNames[self::TYPE_PHPNAME][0] = 'Id'
     *
     * @var array<string, mixed>
     */
    protected static $fieldNames = [
        self::TYPE_PHPNAME       => ['CorrecaoId', 'LoteId', 'DocumentoOriginal', 'CpfCorrigido', 'Linhas', 'CriadoPor', 'CriadoEm', ],
        self::TYPE_CAMELNAME     => ['correcaoId', 'loteId', 'documentoOriginal', 'cpfCorrigido', 'linhas', 'criadoPor', 'criadoEm', ],
        self::TYPE_COLNAME       => [CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID, CertificadoLoteCorrecaoTableMap::COL_LOTE_ID, CertificadoLoteCorrecaoTableMap::COL_DOCUMENTO_ORIGINAL, CertificadoLoteCorrecaoTableMap::COL_CPF_CORRIGIDO, CertificadoLoteCorrecaoTableMap::COL_LINHAS, CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR, CertificadoLoteCorrecaoTableMap::COL_CRIADO_EM, ],
        self::TYPE_FIELDNAME     => ['correcao_id', 'lote_id', 'documento_original', 'cpf_corrigido', 'linhas', 'criado_por', 'criado_em', ],
        self::TYPE_NUM           => [0, 1, 2, 3, 4, 5, 6, ]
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
        self::TYPE_PHPNAME       => ['CorrecaoId' => 0, 'LoteId' => 1, 'DocumentoOriginal' => 2, 'CpfCorrigido' => 3, 'Linhas' => 4, 'CriadoPor' => 5, 'CriadoEm' => 6, ],
        self::TYPE_CAMELNAME     => ['correcaoId' => 0, 'loteId' => 1, 'documentoOriginal' => 2, 'cpfCorrigido' => 3, 'linhas' => 4, 'criadoPor' => 5, 'criadoEm' => 6, ],
        self::TYPE_COLNAME       => [CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID => 0, CertificadoLoteCorrecaoTableMap::COL_LOTE_ID => 1, CertificadoLoteCorrecaoTableMap::COL_DOCUMENTO_ORIGINAL => 2, CertificadoLoteCorrecaoTableMap::COL_CPF_CORRIGIDO => 3, CertificadoLoteCorrecaoTableMap::COL_LINHAS => 4, CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR => 5, CertificadoLoteCorrecaoTableMap::COL_CRIADO_EM => 6, ],
        self::TYPE_FIELDNAME     => ['correcao_id' => 0, 'lote_id' => 1, 'documento_original' => 2, 'cpf_corrigido' => 3, 'linhas' => 4, 'criado_por' => 5, 'criado_em' => 6, ],
        self::TYPE_NUM           => [0, 1, 2, 3, 4, 5, 6, ]
    ];

    /**
     * Holds a list of column names and their normalized version.
     *
     * @var array<string>
     */
    protected $normalizedColumnNameMap = [
        'CorrecaoId' => 'CORRECAO_ID',
        'CertificadoLoteCorrecao.CorrecaoId' => 'CORRECAO_ID',
        'correcaoId' => 'CORRECAO_ID',
        'certificadoLoteCorrecao.correcaoId' => 'CORRECAO_ID',
        'CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID' => 'CORRECAO_ID',
        'COL_CORRECAO_ID' => 'CORRECAO_ID',
        'correcao_id' => 'CORRECAO_ID',
        'certificado_lote_correcao.correcao_id' => 'CORRECAO_ID',
        'LoteId' => 'LOTE_ID',
        'CertificadoLoteCorrecao.LoteId' => 'LOTE_ID',
        'loteId' => 'LOTE_ID',
        'certificadoLoteCorrecao.loteId' => 'LOTE_ID',
        'CertificadoLoteCorrecaoTableMap::COL_LOTE_ID' => 'LOTE_ID',
        'COL_LOTE_ID' => 'LOTE_ID',
        'lote_id' => 'LOTE_ID',
        'certificado_lote_correcao.lote_id' => 'LOTE_ID',
        'DocumentoOriginal' => 'DOCUMENTO_ORIGINAL',
        'CertificadoLoteCorrecao.DocumentoOriginal' => 'DOCUMENTO_ORIGINAL',
        'documentoOriginal' => 'DOCUMENTO_ORIGINAL',
        'certificadoLoteCorrecao.documentoOriginal' => 'DOCUMENTO_ORIGINAL',
        'CertificadoLoteCorrecaoTableMap::COL_DOCUMENTO_ORIGINAL' => 'DOCUMENTO_ORIGINAL',
        'COL_DOCUMENTO_ORIGINAL' => 'DOCUMENTO_ORIGINAL',
        'documento_original' => 'DOCUMENTO_ORIGINAL',
        'certificado_lote_correcao.documento_original' => 'DOCUMENTO_ORIGINAL',
        'CpfCorrigido' => 'CPF_CORRIGIDO',
        'CertificadoLoteCorrecao.CpfCorrigido' => 'CPF_CORRIGIDO',
        'cpfCorrigido' => 'CPF_CORRIGIDO',
        'certificadoLoteCorrecao.cpfCorrigido' => 'CPF_CORRIGIDO',
        'CertificadoLoteCorrecaoTableMap::COL_CPF_CORRIGIDO' => 'CPF_CORRIGIDO',
        'COL_CPF_CORRIGIDO' => 'CPF_CORRIGIDO',
        'cpf_corrigido' => 'CPF_CORRIGIDO',
        'certificado_lote_correcao.cpf_corrigido' => 'CPF_CORRIGIDO',
        'Linhas' => 'LINHAS',
        'CertificadoLoteCorrecao.Linhas' => 'LINHAS',
        'linhas' => 'LINHAS',
        'certificadoLoteCorrecao.linhas' => 'LINHAS',
        'CertificadoLoteCorrecaoTableMap::COL_LINHAS' => 'LINHAS',
        'COL_LINHAS' => 'LINHAS',
        'certificado_lote_correcao.linhas' => 'LINHAS',
        'CriadoPor' => 'CRIADO_POR',
        'CertificadoLoteCorrecao.CriadoPor' => 'CRIADO_POR',
        'criadoPor' => 'CRIADO_POR',
        'certificadoLoteCorrecao.criadoPor' => 'CRIADO_POR',
        'CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR' => 'CRIADO_POR',
        'COL_CRIADO_POR' => 'CRIADO_POR',
        'criado_por' => 'CRIADO_POR',
        'certificado_lote_correcao.criado_por' => 'CRIADO_POR',
        'CriadoEm' => 'CRIADO_EM',
        'CertificadoLoteCorrecao.CriadoEm' => 'CRIADO_EM',
        'criadoEm' => 'CRIADO_EM',
        'certificadoLoteCorrecao.criadoEm' => 'CRIADO_EM',
        'CertificadoLoteCorrecaoTableMap::COL_CRIADO_EM' => 'CRIADO_EM',
        'COL_CRIADO_EM' => 'CRIADO_EM',
        'criado_em' => 'CRIADO_EM',
        'certificado_lote_correcao.criado_em' => 'CRIADO_EM',
    ];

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
        $this->setName('certificado_lote_correcao');
        $this->setPhpName('CertificadoLoteCorrecao');
        $this->setIdentifierQuoting(false);
        $this->setClassName('\\Baja\\Model\\CertificadoLoteCorrecao');
        $this->setPackage('Baja.Model');
        $this->setUseIdGenerator(true);
        // columns
        $this->addPrimaryKey('correcao_id', 'CorrecaoId', 'INTEGER', true, null, null);
        $this->addColumn('lote_id', 'LoteId', 'CHAR', true, 22, null);
        $this->addColumn('documento_original', 'DocumentoOriginal', 'VARCHAR', true, 64, null);
        $this->addColumn('cpf_corrigido', 'CpfCorrigido', 'CHAR', true, 11, null);
        $this->addColumn('linhas', 'Linhas', 'LONGVARCHAR', true, null, null);
        $this->addForeignKey('criado_por', 'CriadoPor', 'INTEGER', 'user', 'user_id', false, null, null);
        $this->addColumn('criado_em', 'CriadoEm', 'TIMESTAMP', true, null, null);
    }

    /**
     * Build the RelationMap objects for this table relationships
     *
     * @return void
     */
    public function buildRelations(): void
    {
        $this->addRelation('User', '\\Baja\\Model\\User', RelationMap::MANY_TO_ONE, array (
  0 =>
  array (
    0 => ':criado_por',
    1 => ':user_id',
  ),
), 'SET NULL', 'CASCADE', null, false);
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
        if ($row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('CorrecaoId', TableMap::TYPE_PHPNAME, $indexType)] === null) {
            return null;
        }

        return null === $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('CorrecaoId', TableMap::TYPE_PHPNAME, $indexType)] || is_scalar($row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('CorrecaoId', TableMap::TYPE_PHPNAME, $indexType)]) || is_callable([$row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('CorrecaoId', TableMap::TYPE_PHPNAME, $indexType)], '__toString']) ? (string) $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('CorrecaoId', TableMap::TYPE_PHPNAME, $indexType)] : $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('CorrecaoId', TableMap::TYPE_PHPNAME, $indexType)];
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
        return (int) $row[
            $indexType == TableMap::TYPE_NUM
                ? 0 + $offset
                : self::translateFieldName('CorrecaoId', TableMap::TYPE_PHPNAME, $indexType)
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
        return $withPrefix ? CertificadoLoteCorrecaoTableMap::CLASS_DEFAULT : CertificadoLoteCorrecaoTableMap::OM_CLASS;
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
     * @return array (CertificadoLoteCorrecao object, last column rank)
     */
    public static function populateObject(array $row, int $offset = 0, string $indexType = TableMap::TYPE_NUM): array
    {
        $key = CertificadoLoteCorrecaoTableMap::getPrimaryKeyHashFromRow($row, $offset, $indexType);
        if (null !== ($obj = CertificadoLoteCorrecaoTableMap::getInstanceFromPool($key))) {
            // We no longer rehydrate the object, since this can cause data loss.
            // See http://www.propelorm.org/ticket/509
            // $obj->hydrate($row, $offset, true); // rehydrate
            $col = $offset + CertificadoLoteCorrecaoTableMap::NUM_HYDRATE_COLUMNS;
        } else {
            $cls = CertificadoLoteCorrecaoTableMap::OM_CLASS;
            /** @var CertificadoLoteCorrecao $obj */
            $obj = new $cls();
            $col = $obj->hydrate($row, $offset, false, $indexType);
            CertificadoLoteCorrecaoTableMap::addInstanceToPool($obj, $key);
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
            $key = CertificadoLoteCorrecaoTableMap::getPrimaryKeyHashFromRow($row, 0, $dataFetcher->getIndexType());
            if (null !== ($obj = CertificadoLoteCorrecaoTableMap::getInstanceFromPool($key))) {
                // We no longer rehydrate the object, since this can cause data loss.
                // See http://www.propelorm.org/ticket/509
                // $obj->hydrate($row, 0, true); // rehydrate
                $results[] = $obj;
            } else {
                /** @var CertificadoLoteCorrecao $obj */
                $obj = new $cls();
                $obj->hydrate($row);
                $results[] = $obj;
                CertificadoLoteCorrecaoTableMap::addInstanceToPool($obj, $key);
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
            $criteria->addSelectColumn(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID);
            $criteria->addSelectColumn(CertificadoLoteCorrecaoTableMap::COL_LOTE_ID);
            $criteria->addSelectColumn(CertificadoLoteCorrecaoTableMap::COL_DOCUMENTO_ORIGINAL);
            $criteria->addSelectColumn(CertificadoLoteCorrecaoTableMap::COL_CPF_CORRIGIDO);
            $criteria->addSelectColumn(CertificadoLoteCorrecaoTableMap::COL_LINHAS);
            $criteria->addSelectColumn(CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR);
            $criteria->addSelectColumn(CertificadoLoteCorrecaoTableMap::COL_CRIADO_EM);
        } else {
            $criteria->addSelectColumn($alias . '.correcao_id');
            $criteria->addSelectColumn($alias . '.lote_id');
            $criteria->addSelectColumn($alias . '.documento_original');
            $criteria->addSelectColumn($alias . '.cpf_corrigido');
            $criteria->addSelectColumn($alias . '.linhas');
            $criteria->addSelectColumn($alias . '.criado_por');
            $criteria->addSelectColumn($alias . '.criado_em');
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
            $criteria->removeSelectColumn(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID);
            $criteria->removeSelectColumn(CertificadoLoteCorrecaoTableMap::COL_LOTE_ID);
            $criteria->removeSelectColumn(CertificadoLoteCorrecaoTableMap::COL_DOCUMENTO_ORIGINAL);
            $criteria->removeSelectColumn(CertificadoLoteCorrecaoTableMap::COL_CPF_CORRIGIDO);
            $criteria->removeSelectColumn(CertificadoLoteCorrecaoTableMap::COL_LINHAS);
            $criteria->removeSelectColumn(CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR);
            $criteria->removeSelectColumn(CertificadoLoteCorrecaoTableMap::COL_CRIADO_EM);
        } else {
            $criteria->removeSelectColumn($alias . '.correcao_id');
            $criteria->removeSelectColumn($alias . '.lote_id');
            $criteria->removeSelectColumn($alias . '.documento_original');
            $criteria->removeSelectColumn($alias . '.cpf_corrigido');
            $criteria->removeSelectColumn($alias . '.linhas');
            $criteria->removeSelectColumn($alias . '.criado_por');
            $criteria->removeSelectColumn($alias . '.criado_em');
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
        return Propel::getServiceContainer()->getDatabaseMap(CertificadoLoteCorrecaoTableMap::DATABASE_NAME)->getTable(CertificadoLoteCorrecaoTableMap::TABLE_NAME);
    }

    /**
     * Performs a DELETE on the database, given a CertificadoLoteCorrecao or Criteria object OR a primary key value.
     *
     * @param mixed $values Criteria or CertificadoLoteCorrecao object or primary key or array of primary keys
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
            $con = Propel::getServiceContainer()->getWriteConnection(CertificadoLoteCorrecaoTableMap::DATABASE_NAME);
        }

        if ($values instanceof Criteria) {
            // rename for clarity
            $criteria = $values;
        } elseif ($values instanceof \Baja\Model\CertificadoLoteCorrecao) { // it's a model object
            // create criteria based on pk values
            $criteria = $values->buildPkeyCriteria();
        } else { // it's a primary key, or an array of pks
            $criteria = new Criteria(CertificadoLoteCorrecaoTableMap::DATABASE_NAME);
            $criteria->add(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID, (array) $values, Criteria::IN);
        }

        $query = CertificadoLoteCorrecaoQuery::create()->mergeWith($criteria);

        if ($values instanceof Criteria) {
            CertificadoLoteCorrecaoTableMap::clearInstancePool();
        } elseif (!is_object($values)) { // it's a primary key, or an array of pks
            foreach ((array) $values as $singleval) {
                CertificadoLoteCorrecaoTableMap::removeInstanceFromPool($singleval);
            }
        }

        return $query->delete($con);
    }

    /**
     * Deletes all rows from the certificado_lote_correcao table.
     *
     * @param ConnectionInterface $con the connection to use
     * @return int The number of affected rows (if supported by underlying database driver).
     */
    public static function doDeleteAll(?ConnectionInterface $con = null): int
    {
        return CertificadoLoteCorrecaoQuery::create()->doDeleteAll($con);
    }

    /**
     * Performs an INSERT on the database, given a CertificadoLoteCorrecao or Criteria object.
     *
     * @param mixed $criteria Criteria or CertificadoLoteCorrecao object containing data that is used to create the INSERT statement.
     * @param ConnectionInterface $con the ConnectionInterface connection to use
     * @return mixed The new primary key.
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     */
    public static function doInsert($criteria, ?ConnectionInterface $con = null)
    {
        if (null === $con) {
            $con = Propel::getServiceContainer()->getWriteConnection(CertificadoLoteCorrecaoTableMap::DATABASE_NAME);
        }

        if ($criteria instanceof Criteria) {
            $criteria = clone $criteria; // rename for clarity
        } else {
            $criteria = $criteria->buildCriteria(); // build Criteria from CertificadoLoteCorrecao object
        }

        if ($criteria->containsKey(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID) && $criteria->keyContainsValue(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID) ) {
            throw new PropelException('Cannot insert a value for auto-increment primary key ('.CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID.')');
        }


        // Set the correct dbName
        $query = CertificadoLoteCorrecaoQuery::create()->mergeWith($criteria);

        // use transaction because $criteria could contain info
        // for more than one table (I guess, conceivably)
        return $con->transaction(function () use ($con, $query) {
            return $query->doInsert($con);
        });
    }

}
