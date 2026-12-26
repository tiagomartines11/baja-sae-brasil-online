<?php

namespace Baja\Model\Map;

use Baja\Model\Input;
use Baja\Model\InputQuery;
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
 * This class defines the structure of the 'input' table.
 *
 *
 *
 * This map class is used by Propel to do runtime db structure discovery.
 * For example, the createSelectSql() method checks the type of a given column used in an
 * ORDER BY clause to know whether it needs to apply SQL to make the ORDER BY case-insensitive
 * (i.e. if it's a text column type).
 */
class InputTableMap extends TableMap
{
    use InstancePoolTrait;
    use TableMapTrait;

    /**
     * The (dot-path) name of this class
     */
    public const CLASS_NAME = 'Baja.Model.Map.InputTableMap';

    /**
     * The default database name for this class
     */
    public const DATABASE_NAME = 'resultados';

    /**
     * The table name for this class
     */
    public const TABLE_NAME = 'input';

    /**
     * The PHP name of this class (PascalCase)
     */
    public const TABLE_PHP_NAME = 'Input';

    /**
     * The related Propel class for this table
     */
    public const OM_CLASS = '\\Baja\\Model\\Input';

    /**
     * A class that can be returned by this tableMap
     */
    public const CLASS_DEFAULT = 'Baja.Model.Input';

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
     * the column name for the evento_id field
     */
    public const COL_EVENTO_ID = 'input.evento_id';

    /**
     * the column name for the prova_id field
     */
    public const COL_PROVA_ID = 'input.prova_id';

    /**
     * the column name for the equipe_id field
     */
    public const COL_EQUIPE_ID = 'input.equipe_id';

    /**
     * the column name for the dados field
     */
    public const COL_DADOS = 'input.dados';

    /**
     * the column name for the vars field
     */
    public const COL_VARS = 'input.vars';

    /**
     * the column name for the pontos field
     */
    public const COL_PONTOS = 'input.pontos';

    /**
     * the column name for the versao field
     */
    public const COL_VERSAO = 'input.versao';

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
        self::TYPE_PHPNAME       => ['EventoId', 'ProvaId', 'EquipeId', 'Dados', 'Vars', 'Pontos', 'Versao', ],
        self::TYPE_CAMELNAME     => ['eventoId', 'provaId', 'equipeId', 'dados', 'vars', 'pontos', 'versao', ],
        self::TYPE_COLNAME       => [InputTableMap::COL_EVENTO_ID, InputTableMap::COL_PROVA_ID, InputTableMap::COL_EQUIPE_ID, InputTableMap::COL_DADOS, InputTableMap::COL_VARS, InputTableMap::COL_PONTOS, InputTableMap::COL_VERSAO, ],
        self::TYPE_FIELDNAME     => ['evento_id', 'prova_id', 'equipe_id', 'dados', 'vars', 'pontos', 'versao', ],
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
        self::TYPE_PHPNAME       => ['EventoId' => 0, 'ProvaId' => 1, 'EquipeId' => 2, 'Dados' => 3, 'Vars' => 4, 'Pontos' => 5, 'Versao' => 6, ],
        self::TYPE_CAMELNAME     => ['eventoId' => 0, 'provaId' => 1, 'equipeId' => 2, 'dados' => 3, 'vars' => 4, 'pontos' => 5, 'versao' => 6, ],
        self::TYPE_COLNAME       => [InputTableMap::COL_EVENTO_ID => 0, InputTableMap::COL_PROVA_ID => 1, InputTableMap::COL_EQUIPE_ID => 2, InputTableMap::COL_DADOS => 3, InputTableMap::COL_VARS => 4, InputTableMap::COL_PONTOS => 5, InputTableMap::COL_VERSAO => 6, ],
        self::TYPE_FIELDNAME     => ['evento_id' => 0, 'prova_id' => 1, 'equipe_id' => 2, 'dados' => 3, 'vars' => 4, 'pontos' => 5, 'versao' => 6, ],
        self::TYPE_NUM           => [0, 1, 2, 3, 4, 5, 6, ]
    ];

    /**
     * Holds a list of column names and their normalized version.
     *
     * @var array<string>
     */
    protected $normalizedColumnNameMap = [
        'EventoId' => 'EVENTO_ID',
        'Input.EventoId' => 'EVENTO_ID',
        'eventoId' => 'EVENTO_ID',
        'input.eventoId' => 'EVENTO_ID',
        'InputTableMap::COL_EVENTO_ID' => 'EVENTO_ID',
        'COL_EVENTO_ID' => 'EVENTO_ID',
        'evento_id' => 'EVENTO_ID',
        'input.evento_id' => 'EVENTO_ID',
        'ProvaId' => 'PROVA_ID',
        'Input.ProvaId' => 'PROVA_ID',
        'provaId' => 'PROVA_ID',
        'input.provaId' => 'PROVA_ID',
        'InputTableMap::COL_PROVA_ID' => 'PROVA_ID',
        'COL_PROVA_ID' => 'PROVA_ID',
        'prova_id' => 'PROVA_ID',
        'input.prova_id' => 'PROVA_ID',
        'EquipeId' => 'EQUIPE_ID',
        'Input.EquipeId' => 'EQUIPE_ID',
        'equipeId' => 'EQUIPE_ID',
        'input.equipeId' => 'EQUIPE_ID',
        'InputTableMap::COL_EQUIPE_ID' => 'EQUIPE_ID',
        'COL_EQUIPE_ID' => 'EQUIPE_ID',
        'equipe_id' => 'EQUIPE_ID',
        'input.equipe_id' => 'EQUIPE_ID',
        'Dados' => 'DADOS',
        'Input.Dados' => 'DADOS',
        'dados' => 'DADOS',
        'input.dados' => 'DADOS',
        'InputTableMap::COL_DADOS' => 'DADOS',
        'COL_DADOS' => 'DADOS',
        'Vars' => 'VARS',
        'Input.Vars' => 'VARS',
        'vars' => 'VARS',
        'input.vars' => 'VARS',
        'InputTableMap::COL_VARS' => 'VARS',
        'COL_VARS' => 'VARS',
        'Pontos' => 'PONTOS',
        'Input.Pontos' => 'PONTOS',
        'pontos' => 'PONTOS',
        'input.pontos' => 'PONTOS',
        'InputTableMap::COL_PONTOS' => 'PONTOS',
        'COL_PONTOS' => 'PONTOS',
        'Versao' => 'VERSAO',
        'Input.Versao' => 'VERSAO',
        'versao' => 'VERSAO',
        'input.versao' => 'VERSAO',
        'InputTableMap::COL_VERSAO' => 'VERSAO',
        'COL_VERSAO' => 'VERSAO',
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
        $this->setName('input');
        $this->setPhpName('Input');
        $this->setIdentifierQuoting(false);
        $this->setClassName('\\Baja\\Model\\Input');
        $this->setPackage('Baja.Model');
        $this->setUseIdGenerator(false);
        // columns
        $this->addForeignPrimaryKey('evento_id', 'EventoId', 'CHAR' , 'prova', 'evento_id', true, 4, null);
        $this->addForeignPrimaryKey('evento_id', 'EventoId', 'CHAR' , 'equipe', 'evento_id', true, 4, null);
        $this->addForeignPrimaryKey('prova_id', 'ProvaId', 'CHAR' , 'prova', 'prova_id', true, 3, null);
        $this->addForeignPrimaryKey('equipe_id', 'EquipeId', 'INTEGER' , 'equipe', 'equipe_id', true, null, null);
        $this->addColumn('dados', 'Dados', 'LONGVARCHAR', false, null, null);
        $this->addColumn('vars', 'Vars', 'LONGVARCHAR', false, null, null);
        $this->addColumn('pontos', 'Pontos', 'LONGVARCHAR', false, null, null);
        $this->addColumn('versao', 'Versao', 'INTEGER', true, null, 0);
    }

    /**
     * Build the RelationMap objects for this table relationships
     *
     * @return void
     */
    public function buildRelations(): void
    {
        $this->addRelation('Prova', '\\Baja\\Model\\Prova', RelationMap::MANY_TO_ONE, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
  1 =>
  array (
    0 => ':prova_id',
    1 => ':prova_id',
  ),
), 'CASCADE', 'CASCADE', null, false);
        $this->addRelation('Equipe', '\\Baja\\Model\\Equipe', RelationMap::MANY_TO_ONE, array (
  0 =>
  array (
    0 => ':evento_id',
    1 => ':evento_id',
  ),
  1 =>
  array (
    0 => ':equipe_id',
    1 => ':equipe_id',
  ),
), 'CASCADE', 'CASCADE', null, false);
    }

    /**
     * Adds an object to the instance pool.
     *
     * Propel keeps cached copies of objects in an instance pool when they are retrieved
     * from the database. In some cases you may need to explicitly add objects
     * to the cache in order to ensure that the same objects are always returned by find*()
     * and findPk*() calls.
     *
     * @param \Baja\Model\Input $obj A \Baja\Model\Input object.
     * @param string|null $key Key (optional) to use for instance map (for performance boost if key was already calculated externally).
     *
     * @return void
     */
    public static function addInstanceToPool(Input $obj, ?string $key = null): void
    {
        if (Propel::isInstancePoolingEnabled()) {
            if (null === $key) {
                $key = serialize([(null === $obj->getEventoId() || is_scalar($obj->getEventoId()) || is_callable([$obj->getEventoId(), '__toString']) ? (string) $obj->getEventoId() : $obj->getEventoId()), (null === $obj->getProvaId() || is_scalar($obj->getProvaId()) || is_callable([$obj->getProvaId(), '__toString']) ? (string) $obj->getProvaId() : $obj->getProvaId()), (null === $obj->getEquipeId() || is_scalar($obj->getEquipeId()) || is_callable([$obj->getEquipeId(), '__toString']) ? (string) $obj->getEquipeId() : $obj->getEquipeId())]);
            } // if key === null
            self::$instances[$key] = $obj;
        }
    }

    /**
     * Removes an object from the instance pool.
     *
     * Propel keeps cached copies of objects in an instance pool when they are retrieved
     * from the database.  In some cases -- especially when you override doDelete
     * methods in your stub classes -- you may need to explicitly remove objects
     * from the cache in order to prevent returning objects that no longer exist.
     *
     * @param mixed $value A \Baja\Model\Input object or a primary key value.
     *
     * @return void
     */
    public static function removeInstanceFromPool($value): void
    {
        if (Propel::isInstancePoolingEnabled() && null !== $value) {
            if (is_object($value) && $value instanceof \Baja\Model\Input) {
                $key = serialize([(null === $value->getEventoId() || is_scalar($value->getEventoId()) || is_callable([$value->getEventoId(), '__toString']) ? (string) $value->getEventoId() : $value->getEventoId()), (null === $value->getProvaId() || is_scalar($value->getProvaId()) || is_callable([$value->getProvaId(), '__toString']) ? (string) $value->getProvaId() : $value->getProvaId()), (null === $value->getEquipeId() || is_scalar($value->getEquipeId()) || is_callable([$value->getEquipeId(), '__toString']) ? (string) $value->getEquipeId() : $value->getEquipeId())]);

            } elseif (is_array($value) && count($value) === 3) {
                // assume we've been passed a primary key";
                $key = serialize([(null === $value[0] || is_scalar($value[0]) || is_callable([$value[0], '__toString']) ? (string) $value[0] : $value[0]), (null === $value[1] || is_scalar($value[1]) || is_callable([$value[1], '__toString']) ? (string) $value[1] : $value[1]), (null === $value[2] || is_scalar($value[2]) || is_callable([$value[2], '__toString']) ? (string) $value[2] : $value[2])]);
            } elseif ($value instanceof Criteria) {
                self::$instances = [];

                return;
            } else {
                $e = new PropelException("Invalid value passed to removeInstanceFromPool().  Expected primary key or \Baja\Model\Input object; got " . (is_object($value) ? get_class($value) . ' object.' : var_export($value, true)));
                throw $e;
            }

            unset(self::$instances[$key]);
        }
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
        if ($row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)] === null && $row[TableMap::TYPE_NUM == $indexType ? 1 + $offset : static::translateFieldName('ProvaId', TableMap::TYPE_PHPNAME, $indexType)] === null && $row[TableMap::TYPE_NUM == $indexType ? 2 + $offset : static::translateFieldName('EquipeId', TableMap::TYPE_PHPNAME, $indexType)] === null) {
            return null;
        }

        return serialize([(null === $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)] || is_scalar($row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)]) || is_callable([$row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)], '__toString']) ? (string) $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)] : $row[TableMap::TYPE_NUM == $indexType ? 0 + $offset : static::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)]), (null === $row[TableMap::TYPE_NUM == $indexType ? 1 + $offset : static::translateFieldName('ProvaId', TableMap::TYPE_PHPNAME, $indexType)] || is_scalar($row[TableMap::TYPE_NUM == $indexType ? 1 + $offset : static::translateFieldName('ProvaId', TableMap::TYPE_PHPNAME, $indexType)]) || is_callable([$row[TableMap::TYPE_NUM == $indexType ? 1 + $offset : static::translateFieldName('ProvaId', TableMap::TYPE_PHPNAME, $indexType)], '__toString']) ? (string) $row[TableMap::TYPE_NUM == $indexType ? 1 + $offset : static::translateFieldName('ProvaId', TableMap::TYPE_PHPNAME, $indexType)] : $row[TableMap::TYPE_NUM == $indexType ? 1 + $offset : static::translateFieldName('ProvaId', TableMap::TYPE_PHPNAME, $indexType)]), (null === $row[TableMap::TYPE_NUM == $indexType ? 2 + $offset : static::translateFieldName('EquipeId', TableMap::TYPE_PHPNAME, $indexType)] || is_scalar($row[TableMap::TYPE_NUM == $indexType ? 2 + $offset : static::translateFieldName('EquipeId', TableMap::TYPE_PHPNAME, $indexType)]) || is_callable([$row[TableMap::TYPE_NUM == $indexType ? 2 + $offset : static::translateFieldName('EquipeId', TableMap::TYPE_PHPNAME, $indexType)], '__toString']) ? (string) $row[TableMap::TYPE_NUM == $indexType ? 2 + $offset : static::translateFieldName('EquipeId', TableMap::TYPE_PHPNAME, $indexType)] : $row[TableMap::TYPE_NUM == $indexType ? 2 + $offset : static::translateFieldName('EquipeId', TableMap::TYPE_PHPNAME, $indexType)])]);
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
            $pks = [];

        $pks[] = (string) $row[
            $indexType == TableMap::TYPE_NUM
                ? 0 + $offset
                : self::translateFieldName('EventoId', TableMap::TYPE_PHPNAME, $indexType)
        ];
        $pks[] = (string) $row[
            $indexType == TableMap::TYPE_NUM
                ? 1 + $offset
                : self::translateFieldName('ProvaId', TableMap::TYPE_PHPNAME, $indexType)
        ];
        $pks[] = (int) $row[
            $indexType == TableMap::TYPE_NUM
                ? 2 + $offset
                : self::translateFieldName('EquipeId', TableMap::TYPE_PHPNAME, $indexType)
        ];

        return $pks;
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
        return $withPrefix ? InputTableMap::CLASS_DEFAULT : InputTableMap::OM_CLASS;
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
     * @return array (Input object, last column rank)
     */
    public static function populateObject(array $row, int $offset = 0, string $indexType = TableMap::TYPE_NUM): array
    {
        $key = InputTableMap::getPrimaryKeyHashFromRow($row, $offset, $indexType);
        if (null !== ($obj = InputTableMap::getInstanceFromPool($key))) {
            // We no longer rehydrate the object, since this can cause data loss.
            // See http://www.propelorm.org/ticket/509
            // $obj->hydrate($row, $offset, true); // rehydrate
            $col = $offset + InputTableMap::NUM_HYDRATE_COLUMNS;
        } else {
            $cls = InputTableMap::OM_CLASS;
            /** @var Input $obj */
            $obj = new $cls();
            $col = $obj->hydrate($row, $offset, false, $indexType);
            InputTableMap::addInstanceToPool($obj, $key);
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
            $key = InputTableMap::getPrimaryKeyHashFromRow($row, 0, $dataFetcher->getIndexType());
            if (null !== ($obj = InputTableMap::getInstanceFromPool($key))) {
                // We no longer rehydrate the object, since this can cause data loss.
                // See http://www.propelorm.org/ticket/509
                // $obj->hydrate($row, 0, true); // rehydrate
                $results[] = $obj;
            } else {
                /** @var Input $obj */
                $obj = new $cls();
                $obj->hydrate($row);
                $results[] = $obj;
                InputTableMap::addInstanceToPool($obj, $key);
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
            $criteria->addSelectColumn(InputTableMap::COL_EVENTO_ID);
            $criteria->addSelectColumn(InputTableMap::COL_PROVA_ID);
            $criteria->addSelectColumn(InputTableMap::COL_EQUIPE_ID);
            $criteria->addSelectColumn(InputTableMap::COL_DADOS);
            $criteria->addSelectColumn(InputTableMap::COL_VARS);
            $criteria->addSelectColumn(InputTableMap::COL_PONTOS);
            $criteria->addSelectColumn(InputTableMap::COL_VERSAO);
        } else {
            $criteria->addSelectColumn($alias . '.evento_id');
            $criteria->addSelectColumn($alias . '.prova_id');
            $criteria->addSelectColumn($alias . '.equipe_id');
            $criteria->addSelectColumn($alias . '.dados');
            $criteria->addSelectColumn($alias . '.vars');
            $criteria->addSelectColumn($alias . '.pontos');
            $criteria->addSelectColumn($alias . '.versao');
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
            $criteria->removeSelectColumn(InputTableMap::COL_EVENTO_ID);
            $criteria->removeSelectColumn(InputTableMap::COL_PROVA_ID);
            $criteria->removeSelectColumn(InputTableMap::COL_EQUIPE_ID);
            $criteria->removeSelectColumn(InputTableMap::COL_DADOS);
            $criteria->removeSelectColumn(InputTableMap::COL_VARS);
            $criteria->removeSelectColumn(InputTableMap::COL_PONTOS);
            $criteria->removeSelectColumn(InputTableMap::COL_VERSAO);
        } else {
            $criteria->removeSelectColumn($alias . '.evento_id');
            $criteria->removeSelectColumn($alias . '.prova_id');
            $criteria->removeSelectColumn($alias . '.equipe_id');
            $criteria->removeSelectColumn($alias . '.dados');
            $criteria->removeSelectColumn($alias . '.vars');
            $criteria->removeSelectColumn($alias . '.pontos');
            $criteria->removeSelectColumn($alias . '.versao');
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
        return Propel::getServiceContainer()->getDatabaseMap(InputTableMap::DATABASE_NAME)->getTable(InputTableMap::TABLE_NAME);
    }

    /**
     * Performs a DELETE on the database, given a Input or Criteria object OR a primary key value.
     *
     * @param mixed $values Criteria or Input object or primary key or array of primary keys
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
            $con = Propel::getServiceContainer()->getWriteConnection(InputTableMap::DATABASE_NAME);
        }

        if ($values instanceof Criteria) {
            // rename for clarity
            $criteria = $values;
        } elseif ($values instanceof \Baja\Model\Input) { // it's a model object
            // create criteria based on pk values
            $criteria = $values->buildPkeyCriteria();
        } else { // it's a primary key, or an array of pks
            $criteria = new Criteria(InputTableMap::DATABASE_NAME);
            // primary key is composite; we therefore, expect
            // the primary key passed to be an array of pkey values
            if (count($values) == count($values, COUNT_RECURSIVE)) {
                // array is not multi-dimensional
                $values = [$values];
            }
            foreach ($values as $value) {
                $criterion = $criteria->getNewCriterion(InputTableMap::COL_EVENTO_ID, $value[0]);
                $criterion->addAnd($criteria->getNewCriterion(InputTableMap::COL_PROVA_ID, $value[1]));
                $criterion->addAnd($criteria->getNewCriterion(InputTableMap::COL_EQUIPE_ID, $value[2]));
                $criteria->addOr($criterion);
            }
        }

        $query = InputQuery::create()->mergeWith($criteria);

        if ($values instanceof Criteria) {
            InputTableMap::clearInstancePool();
        } elseif (!is_object($values)) { // it's a primary key, or an array of pks
            foreach ((array) $values as $singleval) {
                InputTableMap::removeInstanceFromPool($singleval);
            }
        }

        return $query->delete($con);
    }

    /**
     * Deletes all rows from the input table.
     *
     * @param ConnectionInterface $con the connection to use
     * @return int The number of affected rows (if supported by underlying database driver).
     */
    public static function doDeleteAll(?ConnectionInterface $con = null): int
    {
        return InputQuery::create()->doDeleteAll($con);
    }

    /**
     * Performs an INSERT on the database, given a Input or Criteria object.
     *
     * @param mixed $criteria Criteria or Input object containing data that is used to create the INSERT statement.
     * @param ConnectionInterface $con the ConnectionInterface connection to use
     * @return mixed The new primary key.
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     */
    public static function doInsert($criteria, ?ConnectionInterface $con = null)
    {
        if (null === $con) {
            $con = Propel::getServiceContainer()->getWriteConnection(InputTableMap::DATABASE_NAME);
        }

        if ($criteria instanceof Criteria) {
            $criteria = clone $criteria; // rename for clarity
        } else {
            $criteria = $criteria->buildCriteria(); // build Criteria from Input object
        }


        // Set the correct dbName
        $query = InputQuery::create()->mergeWith($criteria);

        // use transaction because $criteria could contain info
        // for more than one table (I guess, conceivably)
        return $con->transaction(function () use ($con, $query) {
            return $query->doInsert($con);
        });
    }

}
