<?php

namespace Baja\Model\Base;

use \DateTime;
use \Exception;
use \PDO;
use Baja\Model\CertificadoLoteCorrecao as ChildCertificadoLoteCorrecao;
use Baja\Model\CertificadoLoteCorrecaoQuery as ChildCertificadoLoteCorrecaoQuery;
use Baja\Model\CertificadoRequerimento as ChildCertificadoRequerimento;
use Baja\Model\CertificadoRequerimentoQuery as ChildCertificadoRequerimentoQuery;
use Baja\Model\Config as ChildConfig;
use Baja\Model\ConfigQuery as ChildConfigQuery;
use Baja\Model\Participante as ChildParticipante;
use Baja\Model\ParticipanteQuery as ChildParticipanteQuery;
use Baja\Model\User as ChildUser;
use Baja\Model\UserQuery as ChildUserQuery;
use Baja\Model\Map\CertificadoLoteCorrecaoTableMap;
use Baja\Model\Map\CertificadoRequerimentoTableMap;
use Baja\Model\Map\ConfigTableMap;
use Baja\Model\Map\ParticipanteTableMap;
use Baja\Model\Map\UserTableMap;
use Propel\Runtime\Propel;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Collection\Collection;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\BadMethodCallException;
use Propel\Runtime\Exception\LogicException;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Parser\AbstractParser;
use Propel\Runtime\Util\PropelDateTime;

/**
 * Base class that represents a row from the 'user' table.
 *
 *
 *
 * @package    propel.generator.Baja.Model.Base
 */
abstract class User implements ActiveRecordInterface
{
    /**
     * TableMap class name
     *
     * @var string
     */
    public const TABLE_MAP = '\\Baja\\Model\\Map\\UserTableMap';


    /**
     * attribute to determine if this object has previously been saved.
     * @var bool
     */
    protected $new = true;

    /**
     * attribute to determine whether this object has been deleted.
     * @var bool
     */
    protected $deleted = false;

    /**
     * The columns that have been modified in current object.
     * Tracking modified columns allows us to only update modified columns.
     * @var array
     */
    protected $modifiedColumns = [];

    /**
     * The (virtual) columns that are added at runtime
     * The formatters can add supplementary columns based on a resultset
     * @var array
     */
    protected $virtualColumns = [];

    /**
     * The value for the user_id field.
     *
     * @var        int
     */
    protected $user_id;

    /**
     * The value for the username field.
     *
     * @var        string|null
     */
    protected $username;

    /**
     * The value for the permissions field.
     *
     * @var        array|null
     */
    protected $permissions;

    /**
     * The unserialized $permissions value - i.e. the persisted object.
     * This is necessary to avoid repeated calls to unserialize() at runtime.
     * @var object
     */
    protected $permissions_unserialized;

    /**
     * The value for the last_login field.
     *
     * @var        DateTime|null
     */
    protected $last_login;

    /**
     * The value for the forum_user_id field.
     *
     * @var        int|null
     */
    protected $forum_user_id;

    /**
     * @var        ObjectCollection|ChildParticipante[] Collection to store aggregation of ChildParticipante objects.
     * @phpstan-var ObjectCollection&\Traversable<ChildParticipante> Collection to store aggregation of ChildParticipante objects.
     */
    protected $collParticipantesRelatedByCriadoPor;
    protected $collParticipantesRelatedByCriadoPorPartial;

    /**
     * @var        ObjectCollection|ChildParticipante[] Collection to store aggregation of ChildParticipante objects.
     * @phpstan-var ObjectCollection&\Traversable<ChildParticipante> Collection to store aggregation of ChildParticipante objects.
     */
    protected $collParticipantesRelatedByAnuladoPor;
    protected $collParticipantesRelatedByAnuladoPorPartial;

    /**
     * @var        ObjectCollection|ChildCertificadoLoteCorrecao[] Collection to store aggregation of ChildCertificadoLoteCorrecao objects.
     * @phpstan-var ObjectCollection&\Traversable<ChildCertificadoLoteCorrecao> Collection to store aggregation of ChildCertificadoLoteCorrecao objects.
     */
    protected $collCertificadoLoteCorrecaos;
    protected $collCertificadoLoteCorrecaosPartial;

    /**
     * @var        ObjectCollection|ChildCertificadoRequerimento[] Collection to store aggregation of ChildCertificadoRequerimento objects.
     * @phpstan-var ObjectCollection&\Traversable<ChildCertificadoRequerimento> Collection to store aggregation of ChildCertificadoRequerimento objects.
     */
    protected $collCertificadoRequerimentos;
    protected $collCertificadoRequerimentosPartial;

    /**
     * @var        ObjectCollection|ChildConfig[] Collection to store aggregation of ChildConfig objects.
     * @phpstan-var ObjectCollection&\Traversable<ChildConfig> Collection to store aggregation of ChildConfig objects.
     */
    protected $collConfigs;
    protected $collConfigsPartial;

    /**
     * Flag to prevent endless save loop, if this object is referenced
     * by another object which falls in this transaction.
     *
     * @var bool
     */
    protected $alreadyInSave = false;

    /**
     * An array of objects scheduled for deletion.
     * @var ObjectCollection|ChildParticipante[]
     * @phpstan-var ObjectCollection&\Traversable<ChildParticipante>
     */
    protected $participantesRelatedByCriadoPorScheduledForDeletion = null;

    /**
     * An array of objects scheduled for deletion.
     * @var ObjectCollection|ChildParticipante[]
     * @phpstan-var ObjectCollection&\Traversable<ChildParticipante>
     */
    protected $participantesRelatedByAnuladoPorScheduledForDeletion = null;

    /**
     * An array of objects scheduled for deletion.
     * @var ObjectCollection|ChildCertificadoLoteCorrecao[]
     * @phpstan-var ObjectCollection&\Traversable<ChildCertificadoLoteCorrecao>
     */
    protected $certificadoLoteCorrecaosScheduledForDeletion = null;

    /**
     * An array of objects scheduled for deletion.
     * @var ObjectCollection|ChildCertificadoRequerimento[]
     * @phpstan-var ObjectCollection&\Traversable<ChildCertificadoRequerimento>
     */
    protected $certificadoRequerimentosScheduledForDeletion = null;

    /**
     * An array of objects scheduled for deletion.
     * @var ObjectCollection|ChildConfig[]
     * @phpstan-var ObjectCollection&\Traversable<ChildConfig>
     */
    protected $configsScheduledForDeletion = null;

    /**
     * Initializes internal state of Baja\Model\Base\User object.
     */
    public function __construct()
    {
    }

    /**
     * Returns whether the object has been modified.
     *
     * @return bool True if the object has been modified.
     */
    public function isModified(): bool
    {
        return !!$this->modifiedColumns;
    }

    /**
     * Has specified column been modified?
     *
     * @param string $col column fully qualified name (TableMap::TYPE_COLNAME), e.g. Book::AUTHOR_ID
     * @return bool True if $col has been modified.
     */
    public function isColumnModified(string $col): bool
    {
        return $this->modifiedColumns && isset($this->modifiedColumns[$col]);
    }

    /**
     * Get the columns that have been modified in this object.
     * @return array A unique list of the modified column names for this object.
     */
    public function getModifiedColumns(): array
    {
        return $this->modifiedColumns ? array_keys($this->modifiedColumns) : [];
    }

    /**
     * Returns whether the object has ever been saved.  This will
     * be false, if the object was retrieved from storage or was created
     * and then saved.
     *
     * @return bool True, if the object has never been persisted.
     */
    public function isNew(): bool
    {
        return $this->new;
    }

    /**
     * Setter for the isNew attribute.  This method will be called
     * by Propel-generated children and objects.
     *
     * @param bool $b the state of the object.
     */
    public function setNew(bool $b): void
    {
        $this->new = $b;
    }

    /**
     * Whether this object has been deleted.
     * @return bool The deleted state of this object.
     */
    public function isDeleted(): bool
    {
        return $this->deleted;
    }

    /**
     * Specify whether this object has been deleted.
     * @param bool $b The deleted state of this object.
     * @return void
     */
    public function setDeleted(bool $b): void
    {
        $this->deleted = $b;
    }

    /**
     * Sets the modified state for the object to be false.
     * @param string $col If supplied, only the specified column is reset.
     * @return void
     */
    public function resetModified(?string $col = null): void
    {
        if (null !== $col) {
            unset($this->modifiedColumns[$col]);
        } else {
            $this->modifiedColumns = [];
        }
    }

    /**
     * Compares this with another <code>User</code> instance.  If
     * <code>obj</code> is an instance of <code>User</code>, delegates to
     * <code>equals(User)</code>.  Otherwise, returns <code>false</code>.
     *
     * @param mixed $obj The object to compare to.
     * @return bool Whether equal to the object specified.
     */
    public function equals($obj): bool
    {
        if (!$obj instanceof static) {
            return false;
        }

        if ($this === $obj) {
            return true;
        }

        if (null === $this->getPrimaryKey() || null === $obj->getPrimaryKey()) {
            return false;
        }

        return $this->getPrimaryKey() === $obj->getPrimaryKey();
    }

    /**
     * Get the associative array of the virtual columns in this object
     *
     * @return array
     */
    public function getVirtualColumns(): array
    {
        return $this->virtualColumns;
    }

    /**
     * Checks the existence of a virtual column in this object
     *
     * @param string $name The virtual column name
     * @return bool
     */
    public function hasVirtualColumn(string $name): bool
    {
        return array_key_exists($name, $this->virtualColumns);
    }

    /**
     * Get the value of a virtual column in this object
     *
     * @param string $name The virtual column name
     * @return mixed
     *
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function getVirtualColumn(string $name)
    {
        if (!$this->hasVirtualColumn($name)) {
            throw new PropelException(sprintf('Cannot get value of nonexistent virtual column `%s`.', $name));
        }

        return $this->virtualColumns[$name];
    }

    /**
     * Set the value of a virtual column in this object
     *
     * @param string $name The virtual column name
     * @param mixed $value The value to give to the virtual column
     *
     * @return $this The current object, for fluid interface
     */
    public function setVirtualColumn(string $name, $value)
    {
        $this->virtualColumns[$name] = $value;

        return $this;
    }

    /**
     * Logs a message using Propel::log().
     *
     * @param string $msg
     * @param int $priority One of the Propel::LOG_* logging levels
     * @return void
     */
    protected function log(string $msg, int $priority = Propel::LOG_INFO): void
    {
        Propel::log(get_class($this) . ': ' . $msg, $priority);
    }

    /**
     * Export the current object properties to a string, using a given parser format
     * <code>
     * $book = BookQuery::create()->findPk(9012);
     * echo $book->exportTo('JSON');
     *  => {"Id":9012,"Title":"Don Juan","ISBN":"0140422161","Price":12.99,"PublisherId":1234,"AuthorId":5678}');
     * </code>
     *
     * @param \Propel\Runtime\Parser\AbstractParser|string $parser An AbstractParser instance, or a format name ('XML', 'YAML', 'JSON', 'CSV')
     * @param bool $includeLazyLoadColumns (optional) Whether to include lazy load(ed) columns. Defaults to TRUE.
     * @param string $keyType (optional) One of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME, TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM. Defaults to TableMap::TYPE_PHPNAME.
     * @return string The exported data
     */
    public function exportTo($parser, bool $includeLazyLoadColumns = true, string $keyType = TableMap::TYPE_PHPNAME): string
    {
        if (!$parser instanceof AbstractParser) {
            $parser = AbstractParser::getParser($parser);
        }

        return $parser->fromArray($this->toArray($keyType, $includeLazyLoadColumns, array(), true));
    }

    /**
     * Clean up internal collections prior to serializing
     * Avoids recursive loops that turn into segmentation faults when serializing
     *
     * @return array<string>
     */
    public function __sleep(): array
    {
        $this->clearAllReferences();

        $cls = new \ReflectionClass($this);
        $propertyNames = [];
        $serializableProperties = array_diff($cls->getProperties(), $cls->getProperties(\ReflectionProperty::IS_STATIC));

        foreach($serializableProperties as $property) {
            $propertyNames[] = $property->getName();
        }

        return $propertyNames;
    }

    /**
     * Get the [user_id] column value.
     *
     * @return int
     */
    public function getUserId()
    {
        return $this->user_id;
    }

    /**
     * Get the [username] column value.
     *
     * @return string|null
     */
    public function getUsername()
    {
        return $this->username;
    }

    /**
     * Get the [permissions] column value.
     *
     * @return array|null
     */
    public function getPermissions()
    {
        if (null === $this->permissions_unserialized) {
            $this->permissions_unserialized = [];
        }
        if (!$this->permissions_unserialized && null !== $this->permissions) {
            $permissions_unserialized = substr($this->permissions, 2, -2);
            $this->permissions_unserialized = '' !== $permissions_unserialized ? explode(' | ', $permissions_unserialized) : array();
        }

        return $this->permissions_unserialized;
    }

    /**
     * Test the presence of a value in the [permissions] array column value.
     * @param mixed $value
     *
     * @return bool
     */
    public function hasPermission($value): bool
    {
        return in_array($value, $this->getPermissions());
    }

    /**
     * Get the [optionally formatted] temporal [last_login] column value.
     *
     *
     * @param string|null $format The date/time format string (either date()-style or strftime()-style).
     *   If format is NULL, then the raw DateTime object will be returned.
     *
     * @return string|DateTime|null Formatted date/time value as string or DateTime object (if format is NULL), NULL if column is NULL, and 0 if column value is 0000-00-00 00:00:00.
     *
     * @throws \Propel\Runtime\Exception\PropelException - if unable to parse/validate the date/time value.
     *
     * @psalm-return ($format is null ? DateTime|null : string|null)
     */
    public function getLastLogin($format = null)
    {
        if ($format === null) {
            return $this->last_login;
        } else {
            return $this->last_login instanceof \DateTimeInterface ? $this->last_login->format($format) : null;
        }
    }

    /**
     * Get the [forum_user_id] column value.
     *
     * @return int|null
     */
    public function getForumUserId()
    {
        return $this->forum_user_id;
    }

    /**
     * Set the value of [user_id] column.
     *
     * @param int $v New value
     * @return $this The current object (for fluent API support)
     */
    public function setUserId($v)
    {
        if ($v !== null) {
            $v = (int) $v;
        }

        if ($this->user_id !== $v) {
            $this->user_id = $v;
            $this->modifiedColumns[UserTableMap::COL_USER_ID] = true;
        }

        return $this;
    }

    /**
     * Set the value of [username] column.
     *
     * @param string|null $v New value
     * @return $this The current object (for fluent API support)
     */
    public function setUsername($v)
    {
        if ($v !== null) {
            $v = (string) $v;
        }

        if ($this->username !== $v) {
            $this->username = $v;
            $this->modifiedColumns[UserTableMap::COL_USERNAME] = true;
        }

        return $this;
    }

    /**
     * Set the value of [permissions] column.
     *
     * @param array|null $v New value
     * @return $this The current object (for fluent API support)
     */
    public function setPermissions($v)
    {
        if ($this->permissions_unserialized !== $v) {
            $this->permissions_unserialized = $v;
            $this->permissions = '| ' . implode(' | ', $v) . ' |';
            $this->modifiedColumns[UserTableMap::COL_PERMISSIONS] = true;
        }

        return $this;
    }

    /**
     * Adds a value to the [permissions] array column value.
     * @param mixed $value
     *
     * @return $this The current object (for fluent API support)
     */
    public function addPermission($value)
    {
        $currentArray = $this->getPermissions();
        $currentArray []= $value;
        $this->setPermissions($currentArray);

        return $this;
    }

    /**
     * Removes a value from the [permissions] array column value.
     * @param mixed $value
     *
     * @return $this The current object (for fluent API support)
     */
    public function removePermission($value)
    {
        $targetArray = [];
        foreach ($this->getPermissions() as $element) {
            if ($element != $value) {
                $targetArray []= $element;
            }
        }
        $this->setPermissions($targetArray);

        return $this;
    }

    /**
     * Sets the value of [last_login] column to a normalized version of the date/time value specified.
     *
     * @param string|integer|\DateTimeInterface|null $v string, integer (timestamp), or \DateTimeInterface value.
     *               Empty strings are treated as NULL.
     * @return $this The current object (for fluent API support)
     */
    public function setLastLogin($v)
    {
        $dt = PropelDateTime::newInstance($v, null, 'DateTime');
        if ($this->last_login !== null || $dt !== null) {
            if ($this->last_login === null || $dt === null || $dt->format("Y-m-d H:i:s.u") !== $this->last_login->format("Y-m-d H:i:s.u")) {
                $this->last_login = $dt === null ? null : clone $dt;
                $this->modifiedColumns[UserTableMap::COL_LAST_LOGIN] = true;
            }
        } // if either are not null

        return $this;
    }

    /**
     * Set the value of [forum_user_id] column.
     *
     * @param int|null $v New value
     * @return $this The current object (for fluent API support)
     */
    public function setForumUserId($v)
    {
        if ($v !== null) {
            $v = (int) $v;
        }

        if ($this->forum_user_id !== $v) {
            $this->forum_user_id = $v;
            $this->modifiedColumns[UserTableMap::COL_FORUM_USER_ID] = true;
        }

        return $this;
    }

    /**
     * Indicates whether the columns in this object are only set to default values.
     *
     * This method can be used in conjunction with isModified() to indicate whether an object is both
     * modified _and_ has some values set which are non-default.
     *
     * @return bool Whether the columns in this object are only been set with default values.
     */
    public function hasOnlyDefaultValues(): bool
    {
        // otherwise, everything was equal, so return TRUE
        return true;
    }

    /**
     * Hydrates (populates) the object variables with values from the database resultset.
     *
     * An offset (0-based "start column") is specified so that objects can be hydrated
     * with a subset of the columns in the resultset rows.  This is needed, for example,
     * for results of JOIN queries where the resultset row includes columns from two or
     * more tables.
     *
     * @param array $row The row returned by DataFetcher->fetch().
     * @param int $startcol 0-based offset column which indicates which resultset column to start with.
     * @param bool $rehydrate Whether this object is being re-hydrated from the database.
     * @param string $indexType The index type of $row. Mostly DataFetcher->getIndexType().
                                  One of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                            TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *
     * @return int next starting column
     * @throws \Propel\Runtime\Exception\PropelException - Any caught Exception will be rewrapped as a PropelException.
     */
    public function hydrate(array $row, int $startcol = 0, bool $rehydrate = false, string $indexType = TableMap::TYPE_NUM): int
    {
        try {

            $col = $row[TableMap::TYPE_NUM == $indexType ? 0 + $startcol : UserTableMap::translateFieldName('UserId', TableMap::TYPE_PHPNAME, $indexType)];
            $this->user_id = (null !== $col) ? (int) $col : null;

            $col = $row[TableMap::TYPE_NUM == $indexType ? 1 + $startcol : UserTableMap::translateFieldName('Username', TableMap::TYPE_PHPNAME, $indexType)];
            $this->username = (null !== $col) ? (string) $col : null;

            $col = $row[TableMap::TYPE_NUM == $indexType ? 2 + $startcol : UserTableMap::translateFieldName('Permissions', TableMap::TYPE_PHPNAME, $indexType)];
            $this->permissions = $col;
            $this->permissions_unserialized = null;

            $col = $row[TableMap::TYPE_NUM == $indexType ? 3 + $startcol : UserTableMap::translateFieldName('LastLogin', TableMap::TYPE_PHPNAME, $indexType)];
            if ($col === '0000-00-00 00:00:00') {
                $col = null;
            }
            $this->last_login = (null !== $col) ? PropelDateTime::newInstance($col, null, 'DateTime') : null;

            $col = $row[TableMap::TYPE_NUM == $indexType ? 4 + $startcol : UserTableMap::translateFieldName('ForumUserId', TableMap::TYPE_PHPNAME, $indexType)];
            $this->forum_user_id = (null !== $col) ? (int) $col : null;

            $this->resetModified();
            $this->setNew(false);

            if ($rehydrate) {
                $this->ensureConsistency();
            }

            return $startcol + 5; // 5 = UserTableMap::NUM_HYDRATE_COLUMNS.

        } catch (Exception $e) {
            throw new PropelException(sprintf('Error populating %s object', '\\Baja\\Model\\User'), 0, $e);
        }
    }

    /**
     * Checks and repairs the internal consistency of the object.
     *
     * This method is executed after an already-instantiated object is re-hydrated
     * from the database.  It exists to check any foreign keys to make sure that
     * the objects related to the current object are correct based on foreign key.
     *
     * You can override this method in the stub class, but you should always invoke
     * the base method from the overridden method (i.e. parent::ensureConsistency()),
     * in case your model changes.
     *
     * @throws \Propel\Runtime\Exception\PropelException
     * @return void
     */
    public function ensureConsistency(): void
    {
    }

    /**
     * Reloads this object from datastore based on primary key and (optionally) resets all associated objects.
     *
     * This will only work if the object has been saved and has a valid primary key set.
     *
     * @param bool $deep (optional) Whether to also de-associated any related objects.
     * @param ConnectionInterface $con (optional) The ConnectionInterface connection to use.
     * @return void
     * @throws \Propel\Runtime\Exception\PropelException - if this object is deleted, unsaved or doesn't have pk match in db
     */
    public function reload(bool $deep = false, ?ConnectionInterface $con = null): void
    {
        if ($this->isDeleted()) {
            throw new PropelException("Cannot reload a deleted object.");
        }

        if ($this->isNew()) {
            throw new PropelException("Cannot reload an unsaved object.");
        }

        if ($con === null) {
            $con = Propel::getServiceContainer()->getReadConnection(UserTableMap::DATABASE_NAME);
        }

        // We don't need to alter the object instance pool; we're just modifying this instance
        // already in the pool.

        $dataFetcher = ChildUserQuery::create(null, $this->buildPkeyCriteria())->setFormatter(ModelCriteria::FORMAT_STATEMENT)->find($con);
        $row = $dataFetcher->fetch();
        $dataFetcher->close();
        if (!$row) {
            throw new PropelException('Cannot find matching row in the database to reload object values.');
        }
        $this->hydrate($row, 0, true, $dataFetcher->getIndexType()); // rehydrate

        if ($deep) {  // also de-associate any related objects?

            $this->collParticipantesRelatedByCriadoPor = null;

            $this->collParticipantesRelatedByAnuladoPor = null;

            $this->collCertificadoLoteCorrecaos = null;

            $this->collCertificadoRequerimentos = null;

            $this->collConfigs = null;

        } // if (deep)
    }

    /**
     * Removes this object from datastore and sets delete attribute.
     *
     * @param ConnectionInterface $con
     * @return void
     * @throws \Propel\Runtime\Exception\PropelException
     * @see User::setDeleted()
     * @see User::isDeleted()
     */
    public function delete(?ConnectionInterface $con = null): void
    {
        if ($this->isDeleted()) {
            throw new PropelException("This object has already been deleted.");
        }

        if ($con === null) {
            $con = Propel::getServiceContainer()->getWriteConnection(UserTableMap::DATABASE_NAME);
        }

        $con->transaction(function () use ($con) {
            $deleteQuery = ChildUserQuery::create()
                ->filterByPrimaryKey($this->getPrimaryKey());
            $ret = $this->preDelete($con);
            if ($ret) {
                $deleteQuery->delete($con);
                $this->postDelete($con);
                $this->setDeleted(true);
            }
        });
    }

    /**
     * Persists this object to the database.
     *
     * If the object is new, it inserts it; otherwise an update is performed.
     * All modified related objects will also be persisted in the doSave()
     * method.  This method wraps all precipitate database operations in a
     * single transaction.
     *
     * @param ConnectionInterface $con
     * @return int The number of rows affected by this insert/update and any referring fk objects' save() operations.
     * @throws \Propel\Runtime\Exception\PropelException
     * @see doSave()
     */
    public function save(?ConnectionInterface $con = null): int
    {
        if ($this->isDeleted()) {
            throw new PropelException("You cannot save an object that has been deleted.");
        }

        if ($this->alreadyInSave) {
            return 0;
        }

        if ($con === null) {
            $con = Propel::getServiceContainer()->getWriteConnection(UserTableMap::DATABASE_NAME);
        }

        return $con->transaction(function () use ($con) {
            $ret = $this->preSave($con);
            $isInsert = $this->isNew();
            if ($isInsert) {
                $ret = $ret && $this->preInsert($con);
            } else {
                $ret = $ret && $this->preUpdate($con);
            }
            if ($ret) {
                $affectedRows = $this->doSave($con);
                if ($isInsert) {
                    $this->postInsert($con);
                } else {
                    $this->postUpdate($con);
                }
                $this->postSave($con);
                UserTableMap::addInstanceToPool($this);
            } else {
                $affectedRows = 0;
            }

            return $affectedRows;
        });
    }

    /**
     * Performs the work of inserting or updating the row in the database.
     *
     * If the object is new, it inserts it; otherwise an update is performed.
     * All related objects are also updated in this method.
     *
     * @param ConnectionInterface $con
     * @return int The number of rows affected by this insert/update and any referring fk objects' save() operations.
     * @throws \Propel\Runtime\Exception\PropelException
     * @see save()
     */
    protected function doSave(ConnectionInterface $con): int
    {
        $affectedRows = 0; // initialize var to track total num of affected rows
        if (!$this->alreadyInSave) {
            $this->alreadyInSave = true;

            if ($this->isNew() || $this->isModified()) {
                // persist changes
                if ($this->isNew()) {
                    $this->doInsert($con);
                    $affectedRows += 1;
                } else {
                    $affectedRows += $this->doUpdate($con);
                }
                $this->resetModified();
            }

            if ($this->participantesRelatedByCriadoPorScheduledForDeletion !== null) {
                if (!$this->participantesRelatedByCriadoPorScheduledForDeletion->isEmpty()) {
                    foreach ($this->participantesRelatedByCriadoPorScheduledForDeletion as $participanteRelatedByCriadoPor) {
                        // need to save related object because we set the relation to null
                        $participanteRelatedByCriadoPor->save($con);
                    }
                    $this->participantesRelatedByCriadoPorScheduledForDeletion = null;
                }
            }

            if ($this->collParticipantesRelatedByCriadoPor !== null) {
                foreach ($this->collParticipantesRelatedByCriadoPor as $referrerFK) {
                    if (!$referrerFK->isDeleted() && ($referrerFK->isNew() || $referrerFK->isModified())) {
                        $affectedRows += $referrerFK->save($con);
                    }
                }
            }

            if ($this->participantesRelatedByAnuladoPorScheduledForDeletion !== null) {
                if (!$this->participantesRelatedByAnuladoPorScheduledForDeletion->isEmpty()) {
                    foreach ($this->participantesRelatedByAnuladoPorScheduledForDeletion as $participanteRelatedByAnuladoPor) {
                        // need to save related object because we set the relation to null
                        $participanteRelatedByAnuladoPor->save($con);
                    }
                    $this->participantesRelatedByAnuladoPorScheduledForDeletion = null;
                }
            }

            if ($this->collParticipantesRelatedByAnuladoPor !== null) {
                foreach ($this->collParticipantesRelatedByAnuladoPor as $referrerFK) {
                    if (!$referrerFK->isDeleted() && ($referrerFK->isNew() || $referrerFK->isModified())) {
                        $affectedRows += $referrerFK->save($con);
                    }
                }
            }

            if ($this->certificadoLoteCorrecaosScheduledForDeletion !== null) {
                if (!$this->certificadoLoteCorrecaosScheduledForDeletion->isEmpty()) {
                    foreach ($this->certificadoLoteCorrecaosScheduledForDeletion as $certificadoLoteCorrecao) {
                        // need to save related object because we set the relation to null
                        $certificadoLoteCorrecao->save($con);
                    }
                    $this->certificadoLoteCorrecaosScheduledForDeletion = null;
                }
            }

            if ($this->collCertificadoLoteCorrecaos !== null) {
                foreach ($this->collCertificadoLoteCorrecaos as $referrerFK) {
                    if (!$referrerFK->isDeleted() && ($referrerFK->isNew() || $referrerFK->isModified())) {
                        $affectedRows += $referrerFK->save($con);
                    }
                }
            }

            if ($this->certificadoRequerimentosScheduledForDeletion !== null) {
                if (!$this->certificadoRequerimentosScheduledForDeletion->isEmpty()) {
                    foreach ($this->certificadoRequerimentosScheduledForDeletion as $certificadoRequerimento) {
                        // need to save related object because we set the relation to null
                        $certificadoRequerimento->save($con);
                    }
                    $this->certificadoRequerimentosScheduledForDeletion = null;
                }
            }

            if ($this->collCertificadoRequerimentos !== null) {
                foreach ($this->collCertificadoRequerimentos as $referrerFK) {
                    if (!$referrerFK->isDeleted() && ($referrerFK->isNew() || $referrerFK->isModified())) {
                        $affectedRows += $referrerFK->save($con);
                    }
                }
            }

            if ($this->configsScheduledForDeletion !== null) {
                if (!$this->configsScheduledForDeletion->isEmpty()) {
                    foreach ($this->configsScheduledForDeletion as $config) {
                        // need to save related object because we set the relation to null
                        $config->save($con);
                    }
                    $this->configsScheduledForDeletion = null;
                }
            }

            if ($this->collConfigs !== null) {
                foreach ($this->collConfigs as $referrerFK) {
                    if (!$referrerFK->isDeleted() && ($referrerFK->isNew() || $referrerFK->isModified())) {
                        $affectedRows += $referrerFK->save($con);
                    }
                }
            }

            $this->alreadyInSave = false;

        }

        return $affectedRows;
    }

    /**
     * Insert the row in the database.
     *
     * @param ConnectionInterface $con
     *
     * @throws \Propel\Runtime\Exception\PropelException
     * @see doSave()
     */
    protected function doInsert(ConnectionInterface $con): void
    {
        $modifiedColumns = [];
        $index = 0;

        $this->modifiedColumns[UserTableMap::COL_USER_ID] = true;
        if (null !== $this->user_id) {
            throw new PropelException('Cannot insert a value for auto-increment primary key (' . UserTableMap::COL_USER_ID . ')');
        }

         // check the columns in natural order for more readable SQL queries
        if ($this->isColumnModified(UserTableMap::COL_USER_ID)) {
            $modifiedColumns[':p' . $index++]  = 'user_id';
        }
        if ($this->isColumnModified(UserTableMap::COL_USERNAME)) {
            $modifiedColumns[':p' . $index++]  = 'username';
        }
        if ($this->isColumnModified(UserTableMap::COL_PERMISSIONS)) {
            $modifiedColumns[':p' . $index++]  = 'permissions';
        }
        if ($this->isColumnModified(UserTableMap::COL_LAST_LOGIN)) {
            $modifiedColumns[':p' . $index++]  = 'last_login';
        }
        if ($this->isColumnModified(UserTableMap::COL_FORUM_USER_ID)) {
            $modifiedColumns[':p' . $index++]  = 'forum_user_id';
        }

        $sql = sprintf(
            'INSERT INTO user (%s) VALUES (%s)',
            implode(', ', $modifiedColumns),
            implode(', ', array_keys($modifiedColumns))
        );

        try {
            $stmt = $con->prepare($sql);
            foreach ($modifiedColumns as $identifier => $columnName) {
                switch ($columnName) {
                    case 'user_id':
                        $stmt->bindValue($identifier, $this->user_id, PDO::PARAM_INT);

                        break;
                    case 'username':
                        $stmt->bindValue($identifier, $this->username, PDO::PARAM_STR);

                        break;
                    case 'permissions':
                        $stmt->bindValue($identifier, $this->permissions, PDO::PARAM_STR);

                        break;
                    case 'last_login':
                        $stmt->bindValue($identifier, $this->last_login ? $this->last_login->format("Y-m-d H:i:s.u") : null, PDO::PARAM_STR);

                        break;
                    case 'forum_user_id':
                        $stmt->bindValue($identifier, $this->forum_user_id, PDO::PARAM_INT);

                        break;
                }
            }
            $stmt->execute();
        } catch (Exception $e) {
            Propel::log($e->getMessage(), Propel::LOG_ERR);
            throw new PropelException(sprintf('Unable to execute INSERT statement [%s]', $sql), 0, $e);
        }

        try {
            $pk = $con->lastInsertId();
        } catch (Exception $e) {
            throw new PropelException('Unable to get autoincrement id.', 0, $e);
        }
        $this->setUserId($pk);

        $this->setNew(false);
    }

    /**
     * Update the row in the database.
     *
     * @param ConnectionInterface $con
     *
     * @return int Number of updated rows
     * @see doSave()
     */
    protected function doUpdate(ConnectionInterface $con): int
    {
        $selectCriteria = $this->buildPkeyCriteria();
        $valuesCriteria = $this->buildCriteria();

        return $selectCriteria->doUpdate($valuesCriteria, $con);
    }

    /**
     * Retrieves a field from the object by name passed in as a string.
     *
     * @param string $name name
     * @param string $type The type of fieldname the $name is of:
     *                     one of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                     TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *                     Defaults to TableMap::TYPE_PHPNAME.
     * @return mixed Value of field.
     */
    public function getByName(string $name, string $type = TableMap::TYPE_PHPNAME)
    {
        $pos = UserTableMap::translateFieldName($name, $type, TableMap::TYPE_NUM);
        $field = $this->getByPosition($pos);

        return $field;
    }

    /**
     * Retrieves a field from the object by Position as specified in the xml schema.
     * Zero-based.
     *
     * @param int $pos Position in XML schema
     * @return mixed Value of field at $pos
     */
    public function getByPosition(int $pos)
    {
        switch ($pos) {
            case 0:
                return $this->getUserId();

            case 1:
                return $this->getUsername();

            case 2:
                return $this->getPermissions();

            case 3:
                return $this->getLastLogin();

            case 4:
                return $this->getForumUserId();

            default:
                return null;
        } // switch()
    }

    /**
     * Exports the object as an array.
     *
     * You can specify the key type of the array by passing one of the class
     * type constants.
     *
     * @param string $keyType (optional) One of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME,
     *                    TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *                    Defaults to TableMap::TYPE_PHPNAME.
     * @param bool $includeLazyLoadColumns (optional) Whether to include lazy loaded columns. Defaults to TRUE.
     * @param array $alreadyDumpedObjects List of objects to skip to avoid recursion
     * @param bool $includeForeignObjects (optional) Whether to include hydrated related objects. Default to FALSE.
     *
     * @return array An associative array containing the field names (as keys) and field values
     */
    public function toArray(string $keyType = TableMap::TYPE_PHPNAME, bool $includeLazyLoadColumns = true, array $alreadyDumpedObjects = [], bool $includeForeignObjects = false): array
    {
        if (isset($alreadyDumpedObjects['User'][$this->hashCode()])) {
            return ['*RECURSION*'];
        }
        $alreadyDumpedObjects['User'][$this->hashCode()] = true;
        $keys = UserTableMap::getFieldNames($keyType);
        $result = [
            $keys[0] => $this->getUserId(),
            $keys[1] => $this->getUsername(),
            $keys[2] => $this->getPermissions(),
            $keys[3] => $this->getLastLogin(),
            $keys[4] => $this->getForumUserId(),
        ];
        if ($result[$keys[3]] instanceof \DateTimeInterface) {
            $result[$keys[3]] = $result[$keys[3]]->format('Y-m-d H:i:s.u');
        }

        $virtualColumns = $this->virtualColumns;
        foreach ($virtualColumns as $key => $virtualColumn) {
            $result[$key] = $virtualColumn;
        }

        if ($includeForeignObjects) {
            if (null !== $this->collParticipantesRelatedByCriadoPor) {

                switch ($keyType) {
                    case TableMap::TYPE_CAMELNAME:
                        $key = 'participantes';
                        break;
                    case TableMap::TYPE_FIELDNAME:
                        $key = 'participantess';
                        break;
                    default:
                        $key = 'Participantes';
                }

                $result[$key] = $this->collParticipantesRelatedByCriadoPor->toArray(null, false, $keyType, $includeLazyLoadColumns, $alreadyDumpedObjects);
            }
            if (null !== $this->collParticipantesRelatedByAnuladoPor) {

                switch ($keyType) {
                    case TableMap::TYPE_CAMELNAME:
                        $key = 'participantes';
                        break;
                    case TableMap::TYPE_FIELDNAME:
                        $key = 'participantess';
                        break;
                    default:
                        $key = 'Participantes';
                }

                $result[$key] = $this->collParticipantesRelatedByAnuladoPor->toArray(null, false, $keyType, $includeLazyLoadColumns, $alreadyDumpedObjects);
            }
            if (null !== $this->collCertificadoLoteCorrecaos) {

                switch ($keyType) {
                    case TableMap::TYPE_CAMELNAME:
                        $key = 'certificadoLoteCorrecaos';
                        break;
                    case TableMap::TYPE_FIELDNAME:
                        $key = 'certificado_lote_correcaos';
                        break;
                    default:
                        $key = 'CertificadoLoteCorrecaos';
                }

                $result[$key] = $this->collCertificadoLoteCorrecaos->toArray(null, false, $keyType, $includeLazyLoadColumns, $alreadyDumpedObjects);
            }
            if (null !== $this->collCertificadoRequerimentos) {

                switch ($keyType) {
                    case TableMap::TYPE_CAMELNAME:
                        $key = 'certificadoRequerimentos';
                        break;
                    case TableMap::TYPE_FIELDNAME:
                        $key = 'certificado_requerimentos';
                        break;
                    default:
                        $key = 'CertificadoRequerimentos';
                }

                $result[$key] = $this->collCertificadoRequerimentos->toArray(null, false, $keyType, $includeLazyLoadColumns, $alreadyDumpedObjects);
            }
            if (null !== $this->collConfigs) {

                switch ($keyType) {
                    case TableMap::TYPE_CAMELNAME:
                        $key = 'configs';
                        break;
                    case TableMap::TYPE_FIELDNAME:
                        $key = 'configs';
                        break;
                    default:
                        $key = 'Configs';
                }

                $result[$key] = $this->collConfigs->toArray(null, false, $keyType, $includeLazyLoadColumns, $alreadyDumpedObjects);
            }
        }

        return $result;
    }

    /**
     * Sets a field from the object by name passed in as a string.
     *
     * @param string $name
     * @param mixed $value field value
     * @param string $type The type of fieldname the $name is of:
     *                one of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME
     *                TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     *                Defaults to TableMap::TYPE_PHPNAME.
     * @return $this
     */
    public function setByName(string $name, $value, string $type = TableMap::TYPE_PHPNAME)
    {
        $pos = UserTableMap::translateFieldName($name, $type, TableMap::TYPE_NUM);

        $this->setByPosition($pos, $value);

        return $this;
    }

    /**
     * Sets a field from the object by Position as specified in the xml schema.
     * Zero-based.
     *
     * @param int $pos position in xml schema
     * @param mixed $value field value
     * @return $this
     */
    public function setByPosition(int $pos, $value)
    {
        switch ($pos) {
            case 0:
                $this->setUserId($value);
                break;
            case 1:
                $this->setUsername($value);
                break;
            case 2:
                if (!is_array($value)) {
                    $v = trim(substr($value, 2, -2));
                    $value = $v ? explode(' | ', $v) : array();
                }
                $this->setPermissions($value);
                break;
            case 3:
                $this->setLastLogin($value);
                break;
            case 4:
                $this->setForumUserId($value);
                break;
        } // switch()

        return $this;
    }

    /**
     * Populates the object using an array.
     *
     * This is particularly useful when populating an object from one of the
     * request arrays (e.g. $_POST).  This method goes through the column
     * names, checking to see whether a matching key exists in populated
     * array. If so the setByName() method is called for that column.
     *
     * You can specify the key type of the array by additionally passing one
     * of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME,
     * TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     * The default key type is the column's TableMap::TYPE_PHPNAME.
     *
     * @param array $arr An array to populate the object from.
     * @param string $keyType The type of keys the array uses.
     * @return $this
     */
    public function fromArray(array $arr, string $keyType = TableMap::TYPE_PHPNAME)
    {
        $keys = UserTableMap::getFieldNames($keyType);

        if (array_key_exists($keys[0], $arr)) {
            $this->setUserId($arr[$keys[0]]);
        }
        if (array_key_exists($keys[1], $arr)) {
            $this->setUsername($arr[$keys[1]]);
        }
        if (array_key_exists($keys[2], $arr)) {
            $this->setPermissions($arr[$keys[2]]);
        }
        if (array_key_exists($keys[3], $arr)) {
            $this->setLastLogin($arr[$keys[3]]);
        }
        if (array_key_exists($keys[4], $arr)) {
            $this->setForumUserId($arr[$keys[4]]);
        }

        return $this;
    }

     /**
     * Populate the current object from a string, using a given parser format
     * <code>
     * $book = new Book();
     * $book->importFrom('JSON', '{"Id":9012,"Title":"Don Juan","ISBN":"0140422161","Price":12.99,"PublisherId":1234,"AuthorId":5678}');
     * </code>
     *
     * You can specify the key type of the array by additionally passing one
     * of the class type constants TableMap::TYPE_PHPNAME, TableMap::TYPE_CAMELNAME,
     * TableMap::TYPE_COLNAME, TableMap::TYPE_FIELDNAME, TableMap::TYPE_NUM.
     * The default key type is the column's TableMap::TYPE_PHPNAME.
     *
     * @param mixed $parser A AbstractParser instance,
     *                       or a format name ('XML', 'YAML', 'JSON', 'CSV')
     * @param string $data The source data to import from
     * @param string $keyType The type of keys the array uses.
     *
     * @return $this The current object, for fluid interface
     */
    public function importFrom($parser, string $data, string $keyType = TableMap::TYPE_PHPNAME)
    {
        if (!$parser instanceof AbstractParser) {
            $parser = AbstractParser::getParser($parser);
        }

        $this->fromArray($parser->toArray($data), $keyType);

        return $this;
    }

    /**
     * Build a Criteria object containing the values of all modified columns in this object.
     *
     * @return \Propel\Runtime\ActiveQuery\Criteria The Criteria object containing all modified values.
     */
    public function buildCriteria(): Criteria
    {
        $criteria = new Criteria(UserTableMap::DATABASE_NAME);

        if ($this->isColumnModified(UserTableMap::COL_USER_ID)) {
            $criteria->add(UserTableMap::COL_USER_ID, $this->user_id);
        }
        if ($this->isColumnModified(UserTableMap::COL_USERNAME)) {
            $criteria->add(UserTableMap::COL_USERNAME, $this->username);
        }
        if ($this->isColumnModified(UserTableMap::COL_PERMISSIONS)) {
            $criteria->add(UserTableMap::COL_PERMISSIONS, $this->permissions);
        }
        if ($this->isColumnModified(UserTableMap::COL_LAST_LOGIN)) {
            $criteria->add(UserTableMap::COL_LAST_LOGIN, $this->last_login);
        }
        if ($this->isColumnModified(UserTableMap::COL_FORUM_USER_ID)) {
            $criteria->add(UserTableMap::COL_FORUM_USER_ID, $this->forum_user_id);
        }

        return $criteria;
    }

    /**
     * Builds a Criteria object containing the primary key for this object.
     *
     * Unlike buildCriteria() this method includes the primary key values regardless
     * of whether they have been modified.
     *
     * @throws LogicException if no primary key is defined
     *
     * @return \Propel\Runtime\ActiveQuery\Criteria The Criteria object containing value(s) for primary key(s).
     */
    public function buildPkeyCriteria(): Criteria
    {
        $criteria = ChildUserQuery::create();
        $criteria->add(UserTableMap::COL_USER_ID, $this->user_id);

        return $criteria;
    }

    /**
     * If the primary key is not null, return the hashcode of the
     * primary key. Otherwise, return the hash code of the object.
     *
     * @return int|string Hashcode
     */
    public function hashCode()
    {
        $validPk = null !== $this->getUserId();

        $validPrimaryKeyFKs = 0;
        $primaryKeyFKs = [];

        if ($validPk) {
            return crc32(json_encode($this->getPrimaryKey(), JSON_UNESCAPED_UNICODE));
        } elseif ($validPrimaryKeyFKs) {
            return crc32(json_encode($primaryKeyFKs, JSON_UNESCAPED_UNICODE));
        }

        return spl_object_hash($this);
    }

    /**
     * Returns the primary key for this object (row).
     * @return int
     */
    public function getPrimaryKey()
    {
        return $this->getUserId();
    }

    /**
     * Generic method to set the primary key (user_id column).
     *
     * @param int|null $key Primary key.
     * @return void
     */
    public function setPrimaryKey(?int $key = null): void
    {
        $this->setUserId($key);
    }

    /**
     * Returns true if the primary key for this object is null.
     *
     * @return bool
     */
    public function isPrimaryKeyNull(): bool
    {
        return null === $this->getUserId();
    }

    /**
     * Sets contents of passed object to values from current object.
     *
     * If desired, this method can also make copies of all associated (fkey referrers)
     * objects.
     *
     * @param object $copyObj An object of \Baja\Model\User (or compatible) type.
     * @param bool $deepCopy Whether to also copy all rows that refer (by fkey) to the current row.
     * @param bool $makeNew Whether to reset autoincrement PKs and make the object new.
     * @throws \Propel\Runtime\Exception\PropelException
     * @return void
     */
    public function copyInto(object $copyObj, bool $deepCopy = false, bool $makeNew = true): void
    {
        $copyObj->setUsername($this->getUsername());
        $copyObj->setPermissions($this->getPermissions());
        $copyObj->setLastLogin($this->getLastLogin());
        $copyObj->setForumUserId($this->getForumUserId());

        if ($deepCopy) {
            // important: temporarily setNew(false) because this affects the behavior of
            // the getter/setter methods for fkey referrer objects.
            $copyObj->setNew(false);

            foreach ($this->getParticipantesRelatedByCriadoPor() as $relObj) {
                if ($relObj !== $this) {  // ensure that we don't try to copy a reference to ourselves
                    $copyObj->addParticipanteRelatedByCriadoPor($relObj->copy($deepCopy));
                }
            }

            foreach ($this->getParticipantesRelatedByAnuladoPor() as $relObj) {
                if ($relObj !== $this) {  // ensure that we don't try to copy a reference to ourselves
                    $copyObj->addParticipanteRelatedByAnuladoPor($relObj->copy($deepCopy));
                }
            }

            foreach ($this->getCertificadoLoteCorrecaos() as $relObj) {
                if ($relObj !== $this) {  // ensure that we don't try to copy a reference to ourselves
                    $copyObj->addCertificadoLoteCorrecao($relObj->copy($deepCopy));
                }
            }

            foreach ($this->getCertificadoRequerimentos() as $relObj) {
                if ($relObj !== $this) {  // ensure that we don't try to copy a reference to ourselves
                    $copyObj->addCertificadoRequerimento($relObj->copy($deepCopy));
                }
            }

            foreach ($this->getConfigs() as $relObj) {
                if ($relObj !== $this) {  // ensure that we don't try to copy a reference to ourselves
                    $copyObj->addConfig($relObj->copy($deepCopy));
                }
            }

        } // if ($deepCopy)

        if ($makeNew) {
            $copyObj->setNew(true);
            $copyObj->setUserId(NULL); // this is a auto-increment column, so set to default value
        }
    }

    /**
     * Makes a copy of this object that will be inserted as a new row in table when saved.
     * It creates a new object filling in the simple attributes, but skipping any primary
     * keys that are defined for the table.
     *
     * If desired, this method can also make copies of all associated (fkey referrers)
     * objects.
     *
     * @param bool $deepCopy Whether to also copy all rows that refer (by fkey) to the current row.
     * @return \Baja\Model\User Clone of current object.
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function copy(bool $deepCopy = false)
    {
        // we use get_class(), because this might be a subclass
        $clazz = get_class($this);
        $copyObj = new $clazz();
        $this->copyInto($copyObj, $deepCopy);

        return $copyObj;
    }


    /**
     * Initializes a collection based on the name of a relation.
     * Avoids crafting an 'init[$relationName]s' method name
     * that wouldn't work when StandardEnglishPluralizer is used.
     *
     * @param string $relationName The name of the relation to initialize
     * @return void
     */
    public function initRelation($relationName): void
    {
        if ('ParticipanteRelatedByCriadoPor' === $relationName) {
            $this->initParticipantesRelatedByCriadoPor();
            return;
        }
        if ('ParticipanteRelatedByAnuladoPor' === $relationName) {
            $this->initParticipantesRelatedByAnuladoPor();
            return;
        }
        if ('CertificadoLoteCorrecao' === $relationName) {
            $this->initCertificadoLoteCorrecaos();
            return;
        }
        if ('CertificadoRequerimento' === $relationName) {
            $this->initCertificadoRequerimentos();
            return;
        }
        if ('Config' === $relationName) {
            $this->initConfigs();
            return;
        }
    }

    /**
     * Clears out the collParticipantesRelatedByCriadoPor collection
     *
     * This does not modify the database; however, it will remove any associated objects, causing
     * them to be refetched by subsequent calls to accessor method.
     *
     * @return $this
     * @see addParticipantesRelatedByCriadoPor()
     */
    public function clearParticipantesRelatedByCriadoPor()
    {
        $this->collParticipantesRelatedByCriadoPor = null; // important to set this to NULL since that means it is uninitialized

        return $this;
    }

    /**
     * Reset is the collParticipantesRelatedByCriadoPor collection loaded partially.
     *
     * @return void
     */
    public function resetPartialParticipantesRelatedByCriadoPor($v = true): void
    {
        $this->collParticipantesRelatedByCriadoPorPartial = $v;
    }

    /**
     * Initializes the collParticipantesRelatedByCriadoPor collection.
     *
     * By default this just sets the collParticipantesRelatedByCriadoPor collection to an empty array (like clearcollParticipantesRelatedByCriadoPor());
     * however, you may wish to override this method in your stub class to provide setting appropriate
     * to your application -- for example, setting the initial array to the values stored in database.
     *
     * @param bool $overrideExisting If set to true, the method call initializes
     *                                        the collection even if it is not empty
     *
     * @return void
     */
    public function initParticipantesRelatedByCriadoPor(bool $overrideExisting = true): void
    {
        if (null !== $this->collParticipantesRelatedByCriadoPor && !$overrideExisting) {
            return;
        }

        $collectionClassName = ParticipanteTableMap::getTableMap()->getCollectionClassName();

        $this->collParticipantesRelatedByCriadoPor = new $collectionClassName;
        $this->collParticipantesRelatedByCriadoPor->setModel('\Baja\Model\Participante');
    }

    /**
     * Gets an array of ChildParticipante objects which contain a foreign key that references this object.
     *
     * If the $criteria is not null, it is used to always fetch the results from the database.
     * Otherwise the results are fetched from the database the first time, then cached.
     * Next time the same method is called without $criteria, the cached collection is returned.
     * If this ChildUser is new, it will return
     * an empty collection or the current collection; the criteria is ignored on a new object.
     *
     * @param Criteria $criteria optional Criteria object to narrow the query
     * @param ConnectionInterface $con optional connection object
     * @return ObjectCollection|ChildParticipante[] List of ChildParticipante objects
     * @phpstan-return ObjectCollection&\Traversable<ChildParticipante> List of ChildParticipante objects
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function getParticipantesRelatedByCriadoPor(?Criteria $criteria = null, ?ConnectionInterface $con = null)
    {
        $partial = $this->collParticipantesRelatedByCriadoPorPartial && !$this->isNew();
        if (null === $this->collParticipantesRelatedByCriadoPor || null !== $criteria || $partial) {
            if ($this->isNew()) {
                // return empty collection
                if (null === $this->collParticipantesRelatedByCriadoPor) {
                    $this->initParticipantesRelatedByCriadoPor();
                } else {
                    $collectionClassName = ParticipanteTableMap::getTableMap()->getCollectionClassName();

                    $collParticipantesRelatedByCriadoPor = new $collectionClassName;
                    $collParticipantesRelatedByCriadoPor->setModel('\Baja\Model\Participante');

                    return $collParticipantesRelatedByCriadoPor;
                }
            } else {
                $collParticipantesRelatedByCriadoPor = ChildParticipanteQuery::create(null, $criteria)
                    ->filterByUserRelatedByCriadoPor($this)
                    ->find($con);

                if (null !== $criteria) {
                    if (false !== $this->collParticipantesRelatedByCriadoPorPartial && count($collParticipantesRelatedByCriadoPor)) {
                        $this->initParticipantesRelatedByCriadoPor(false);

                        foreach ($collParticipantesRelatedByCriadoPor as $obj) {
                            if (false == $this->collParticipantesRelatedByCriadoPor->contains($obj)) {
                                $this->collParticipantesRelatedByCriadoPor->append($obj);
                            }
                        }

                        $this->collParticipantesRelatedByCriadoPorPartial = true;
                    }

                    return $collParticipantesRelatedByCriadoPor;
                }

                if ($partial && $this->collParticipantesRelatedByCriadoPor) {
                    foreach ($this->collParticipantesRelatedByCriadoPor as $obj) {
                        if ($obj->isNew()) {
                            $collParticipantesRelatedByCriadoPor[] = $obj;
                        }
                    }
                }

                $this->collParticipantesRelatedByCriadoPor = $collParticipantesRelatedByCriadoPor;
                $this->collParticipantesRelatedByCriadoPorPartial = false;
            }
        }

        return $this->collParticipantesRelatedByCriadoPor;
    }

    /**
     * Sets a collection of ChildParticipante objects related by a one-to-many relationship
     * to the current object.
     * It will also schedule objects for deletion based on a diff between old objects (aka persisted)
     * and new objects from the given Propel collection.
     *
     * @param Collection $participantesRelatedByCriadoPor A Propel collection.
     * @param ConnectionInterface $con Optional connection object
     * @return $this The current object (for fluent API support)
     */
    public function setParticipantesRelatedByCriadoPor(Collection $participantesRelatedByCriadoPor, ?ConnectionInterface $con = null)
    {
        /** @var ChildParticipante[] $participantesRelatedByCriadoPorToDelete */
        $participantesRelatedByCriadoPorToDelete = $this->getParticipantesRelatedByCriadoPor(new Criteria(), $con)->diff($participantesRelatedByCriadoPor);


        $this->participantesRelatedByCriadoPorScheduledForDeletion = $participantesRelatedByCriadoPorToDelete;

        foreach ($participantesRelatedByCriadoPorToDelete as $participanteRelatedByCriadoPorRemoved) {
            $participanteRelatedByCriadoPorRemoved->setUserRelatedByCriadoPor(null);
        }

        $this->collParticipantesRelatedByCriadoPor = null;
        foreach ($participantesRelatedByCriadoPor as $participanteRelatedByCriadoPor) {
            $this->addParticipanteRelatedByCriadoPor($participanteRelatedByCriadoPor);
        }

        $this->collParticipantesRelatedByCriadoPor = $participantesRelatedByCriadoPor;
        $this->collParticipantesRelatedByCriadoPorPartial = false;

        return $this;
    }

    /**
     * Returns the number of related Participante objects.
     *
     * @param Criteria $criteria
     * @param bool $distinct
     * @param ConnectionInterface $con
     * @return int Count of related Participante objects.
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function countParticipantesRelatedByCriadoPor(?Criteria $criteria = null, bool $distinct = false, ?ConnectionInterface $con = null): int
    {
        $partial = $this->collParticipantesRelatedByCriadoPorPartial && !$this->isNew();
        if (null === $this->collParticipantesRelatedByCriadoPor || null !== $criteria || $partial) {
            if ($this->isNew() && null === $this->collParticipantesRelatedByCriadoPor) {
                return 0;
            }

            if ($partial && !$criteria) {
                return count($this->getParticipantesRelatedByCriadoPor());
            }

            $query = ChildParticipanteQuery::create(null, $criteria);
            if ($distinct) {
                $query->distinct();
            }

            return $query
                ->filterByUserRelatedByCriadoPor($this)
                ->count($con);
        }

        return count($this->collParticipantesRelatedByCriadoPor);
    }

    /**
     * Method called to associate a ChildParticipante object to this object
     * through the ChildParticipante foreign key attribute.
     *
     * @param ChildParticipante $l ChildParticipante
     * @return $this The current object (for fluent API support)
     */
    public function addParticipanteRelatedByCriadoPor(ChildParticipante $l)
    {
        if ($this->collParticipantesRelatedByCriadoPor === null) {
            $this->initParticipantesRelatedByCriadoPor();
            $this->collParticipantesRelatedByCriadoPorPartial = true;
        }

        if (!$this->collParticipantesRelatedByCriadoPor->contains($l)) {
            $this->doAddParticipanteRelatedByCriadoPor($l);

            if ($this->participantesRelatedByCriadoPorScheduledForDeletion and $this->participantesRelatedByCriadoPorScheduledForDeletion->contains($l)) {
                $this->participantesRelatedByCriadoPorScheduledForDeletion->remove($this->participantesRelatedByCriadoPorScheduledForDeletion->search($l));
            }
        }

        return $this;
    }

    /**
     * @param ChildParticipante $participanteRelatedByCriadoPor The ChildParticipante object to add.
     */
    protected function doAddParticipanteRelatedByCriadoPor(ChildParticipante $participanteRelatedByCriadoPor): void
    {
        $this->collParticipantesRelatedByCriadoPor[]= $participanteRelatedByCriadoPor;
        $participanteRelatedByCriadoPor->setUserRelatedByCriadoPor($this);
    }

    /**
     * @param ChildParticipante $participanteRelatedByCriadoPor The ChildParticipante object to remove.
     * @return $this The current object (for fluent API support)
     */
    public function removeParticipanteRelatedByCriadoPor(ChildParticipante $participanteRelatedByCriadoPor)
    {
        if ($this->getParticipantesRelatedByCriadoPor()->contains($participanteRelatedByCriadoPor)) {
            $pos = $this->collParticipantesRelatedByCriadoPor->search($participanteRelatedByCriadoPor);
            $this->collParticipantesRelatedByCriadoPor->remove($pos);
            if (null === $this->participantesRelatedByCriadoPorScheduledForDeletion) {
                $this->participantesRelatedByCriadoPorScheduledForDeletion = clone $this->collParticipantesRelatedByCriadoPor;
                $this->participantesRelatedByCriadoPorScheduledForDeletion->clear();
            }
            $this->participantesRelatedByCriadoPorScheduledForDeletion[]= $participanteRelatedByCriadoPor;
            $participanteRelatedByCriadoPor->setUserRelatedByCriadoPor(null);
        }

        return $this;
    }


    /**
     * If this collection has already been initialized with
     * an identical criteria, it returns the collection.
     * Otherwise if this User is new, it will return
     * an empty collection; or if this User has previously
     * been saved, it will retrieve related ParticipantesRelatedByCriadoPor from storage.
     *
     * This method is protected by default in order to keep the public
     * api reasonable.  You can provide public methods for those you
     * actually need in User.
     *
     * @param Criteria $criteria optional Criteria object to narrow the query
     * @param ConnectionInterface $con optional connection object
     * @param string $joinBehavior optional join type to use (defaults to Criteria::LEFT_JOIN)
     * @return ObjectCollection|ChildParticipante[] List of ChildParticipante objects
     * @phpstan-return ObjectCollection&\Traversable<ChildParticipante}> List of ChildParticipante objects
     */
    public function getParticipantesRelatedByCriadoPorJoinEvento(?Criteria $criteria = null, ?ConnectionInterface $con = null, $joinBehavior = Criteria::LEFT_JOIN)
    {
        $query = ChildParticipanteQuery::create(null, $criteria);
        $query->joinWith('Evento', $joinBehavior);

        return $this->getParticipantesRelatedByCriadoPor($query, $con);
    }

    /**
     * Clears out the collParticipantesRelatedByAnuladoPor collection
     *
     * This does not modify the database; however, it will remove any associated objects, causing
     * them to be refetched by subsequent calls to accessor method.
     *
     * @return $this
     * @see addParticipantesRelatedByAnuladoPor()
     */
    public function clearParticipantesRelatedByAnuladoPor()
    {
        $this->collParticipantesRelatedByAnuladoPor = null; // important to set this to NULL since that means it is uninitialized

        return $this;
    }

    /**
     * Reset is the collParticipantesRelatedByAnuladoPor collection loaded partially.
     *
     * @return void
     */
    public function resetPartialParticipantesRelatedByAnuladoPor($v = true): void
    {
        $this->collParticipantesRelatedByAnuladoPorPartial = $v;
    }

    /**
     * Initializes the collParticipantesRelatedByAnuladoPor collection.
     *
     * By default this just sets the collParticipantesRelatedByAnuladoPor collection to an empty array (like clearcollParticipantesRelatedByAnuladoPor());
     * however, you may wish to override this method in your stub class to provide setting appropriate
     * to your application -- for example, setting the initial array to the values stored in database.
     *
     * @param bool $overrideExisting If set to true, the method call initializes
     *                                        the collection even if it is not empty
     *
     * @return void
     */
    public function initParticipantesRelatedByAnuladoPor(bool $overrideExisting = true): void
    {
        if (null !== $this->collParticipantesRelatedByAnuladoPor && !$overrideExisting) {
            return;
        }

        $collectionClassName = ParticipanteTableMap::getTableMap()->getCollectionClassName();

        $this->collParticipantesRelatedByAnuladoPor = new $collectionClassName;
        $this->collParticipantesRelatedByAnuladoPor->setModel('\Baja\Model\Participante');
    }

    /**
     * Gets an array of ChildParticipante objects which contain a foreign key that references this object.
     *
     * If the $criteria is not null, it is used to always fetch the results from the database.
     * Otherwise the results are fetched from the database the first time, then cached.
     * Next time the same method is called without $criteria, the cached collection is returned.
     * If this ChildUser is new, it will return
     * an empty collection or the current collection; the criteria is ignored on a new object.
     *
     * @param Criteria $criteria optional Criteria object to narrow the query
     * @param ConnectionInterface $con optional connection object
     * @return ObjectCollection|ChildParticipante[] List of ChildParticipante objects
     * @phpstan-return ObjectCollection&\Traversable<ChildParticipante> List of ChildParticipante objects
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function getParticipantesRelatedByAnuladoPor(?Criteria $criteria = null, ?ConnectionInterface $con = null)
    {
        $partial = $this->collParticipantesRelatedByAnuladoPorPartial && !$this->isNew();
        if (null === $this->collParticipantesRelatedByAnuladoPor || null !== $criteria || $partial) {
            if ($this->isNew()) {
                // return empty collection
                if (null === $this->collParticipantesRelatedByAnuladoPor) {
                    $this->initParticipantesRelatedByAnuladoPor();
                } else {
                    $collectionClassName = ParticipanteTableMap::getTableMap()->getCollectionClassName();

                    $collParticipantesRelatedByAnuladoPor = new $collectionClassName;
                    $collParticipantesRelatedByAnuladoPor->setModel('\Baja\Model\Participante');

                    return $collParticipantesRelatedByAnuladoPor;
                }
            } else {
                $collParticipantesRelatedByAnuladoPor = ChildParticipanteQuery::create(null, $criteria)
                    ->filterByUserRelatedByAnuladoPor($this)
                    ->find($con);

                if (null !== $criteria) {
                    if (false !== $this->collParticipantesRelatedByAnuladoPorPartial && count($collParticipantesRelatedByAnuladoPor)) {
                        $this->initParticipantesRelatedByAnuladoPor(false);

                        foreach ($collParticipantesRelatedByAnuladoPor as $obj) {
                            if (false == $this->collParticipantesRelatedByAnuladoPor->contains($obj)) {
                                $this->collParticipantesRelatedByAnuladoPor->append($obj);
                            }
                        }

                        $this->collParticipantesRelatedByAnuladoPorPartial = true;
                    }

                    return $collParticipantesRelatedByAnuladoPor;
                }

                if ($partial && $this->collParticipantesRelatedByAnuladoPor) {
                    foreach ($this->collParticipantesRelatedByAnuladoPor as $obj) {
                        if ($obj->isNew()) {
                            $collParticipantesRelatedByAnuladoPor[] = $obj;
                        }
                    }
                }

                $this->collParticipantesRelatedByAnuladoPor = $collParticipantesRelatedByAnuladoPor;
                $this->collParticipantesRelatedByAnuladoPorPartial = false;
            }
        }

        return $this->collParticipantesRelatedByAnuladoPor;
    }

    /**
     * Sets a collection of ChildParticipante objects related by a one-to-many relationship
     * to the current object.
     * It will also schedule objects for deletion based on a diff between old objects (aka persisted)
     * and new objects from the given Propel collection.
     *
     * @param Collection $participantesRelatedByAnuladoPor A Propel collection.
     * @param ConnectionInterface $con Optional connection object
     * @return $this The current object (for fluent API support)
     */
    public function setParticipantesRelatedByAnuladoPor(Collection $participantesRelatedByAnuladoPor, ?ConnectionInterface $con = null)
    {
        /** @var ChildParticipante[] $participantesRelatedByAnuladoPorToDelete */
        $participantesRelatedByAnuladoPorToDelete = $this->getParticipantesRelatedByAnuladoPor(new Criteria(), $con)->diff($participantesRelatedByAnuladoPor);


        $this->participantesRelatedByAnuladoPorScheduledForDeletion = $participantesRelatedByAnuladoPorToDelete;

        foreach ($participantesRelatedByAnuladoPorToDelete as $participanteRelatedByAnuladoPorRemoved) {
            $participanteRelatedByAnuladoPorRemoved->setUserRelatedByAnuladoPor(null);
        }

        $this->collParticipantesRelatedByAnuladoPor = null;
        foreach ($participantesRelatedByAnuladoPor as $participanteRelatedByAnuladoPor) {
            $this->addParticipanteRelatedByAnuladoPor($participanteRelatedByAnuladoPor);
        }

        $this->collParticipantesRelatedByAnuladoPor = $participantesRelatedByAnuladoPor;
        $this->collParticipantesRelatedByAnuladoPorPartial = false;

        return $this;
    }

    /**
     * Returns the number of related Participante objects.
     *
     * @param Criteria $criteria
     * @param bool $distinct
     * @param ConnectionInterface $con
     * @return int Count of related Participante objects.
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function countParticipantesRelatedByAnuladoPor(?Criteria $criteria = null, bool $distinct = false, ?ConnectionInterface $con = null): int
    {
        $partial = $this->collParticipantesRelatedByAnuladoPorPartial && !$this->isNew();
        if (null === $this->collParticipantesRelatedByAnuladoPor || null !== $criteria || $partial) {
            if ($this->isNew() && null === $this->collParticipantesRelatedByAnuladoPor) {
                return 0;
            }

            if ($partial && !$criteria) {
                return count($this->getParticipantesRelatedByAnuladoPor());
            }

            $query = ChildParticipanteQuery::create(null, $criteria);
            if ($distinct) {
                $query->distinct();
            }

            return $query
                ->filterByUserRelatedByAnuladoPor($this)
                ->count($con);
        }

        return count($this->collParticipantesRelatedByAnuladoPor);
    }

    /**
     * Method called to associate a ChildParticipante object to this object
     * through the ChildParticipante foreign key attribute.
     *
     * @param ChildParticipante $l ChildParticipante
     * @return $this The current object (for fluent API support)
     */
    public function addParticipanteRelatedByAnuladoPor(ChildParticipante $l)
    {
        if ($this->collParticipantesRelatedByAnuladoPor === null) {
            $this->initParticipantesRelatedByAnuladoPor();
            $this->collParticipantesRelatedByAnuladoPorPartial = true;
        }

        if (!$this->collParticipantesRelatedByAnuladoPor->contains($l)) {
            $this->doAddParticipanteRelatedByAnuladoPor($l);

            if ($this->participantesRelatedByAnuladoPorScheduledForDeletion and $this->participantesRelatedByAnuladoPorScheduledForDeletion->contains($l)) {
                $this->participantesRelatedByAnuladoPorScheduledForDeletion->remove($this->participantesRelatedByAnuladoPorScheduledForDeletion->search($l));
            }
        }

        return $this;
    }

    /**
     * @param ChildParticipante $participanteRelatedByAnuladoPor The ChildParticipante object to add.
     */
    protected function doAddParticipanteRelatedByAnuladoPor(ChildParticipante $participanteRelatedByAnuladoPor): void
    {
        $this->collParticipantesRelatedByAnuladoPor[]= $participanteRelatedByAnuladoPor;
        $participanteRelatedByAnuladoPor->setUserRelatedByAnuladoPor($this);
    }

    /**
     * @param ChildParticipante $participanteRelatedByAnuladoPor The ChildParticipante object to remove.
     * @return $this The current object (for fluent API support)
     */
    public function removeParticipanteRelatedByAnuladoPor(ChildParticipante $participanteRelatedByAnuladoPor)
    {
        if ($this->getParticipantesRelatedByAnuladoPor()->contains($participanteRelatedByAnuladoPor)) {
            $pos = $this->collParticipantesRelatedByAnuladoPor->search($participanteRelatedByAnuladoPor);
            $this->collParticipantesRelatedByAnuladoPor->remove($pos);
            if (null === $this->participantesRelatedByAnuladoPorScheduledForDeletion) {
                $this->participantesRelatedByAnuladoPorScheduledForDeletion = clone $this->collParticipantesRelatedByAnuladoPor;
                $this->participantesRelatedByAnuladoPorScheduledForDeletion->clear();
            }
            $this->participantesRelatedByAnuladoPorScheduledForDeletion[]= $participanteRelatedByAnuladoPor;
            $participanteRelatedByAnuladoPor->setUserRelatedByAnuladoPor(null);
        }

        return $this;
    }


    /**
     * If this collection has already been initialized with
     * an identical criteria, it returns the collection.
     * Otherwise if this User is new, it will return
     * an empty collection; or if this User has previously
     * been saved, it will retrieve related ParticipantesRelatedByAnuladoPor from storage.
     *
     * This method is protected by default in order to keep the public
     * api reasonable.  You can provide public methods for those you
     * actually need in User.
     *
     * @param Criteria $criteria optional Criteria object to narrow the query
     * @param ConnectionInterface $con optional connection object
     * @param string $joinBehavior optional join type to use (defaults to Criteria::LEFT_JOIN)
     * @return ObjectCollection|ChildParticipante[] List of ChildParticipante objects
     * @phpstan-return ObjectCollection&\Traversable<ChildParticipante}> List of ChildParticipante objects
     */
    public function getParticipantesRelatedByAnuladoPorJoinEvento(?Criteria $criteria = null, ?ConnectionInterface $con = null, $joinBehavior = Criteria::LEFT_JOIN)
    {
        $query = ChildParticipanteQuery::create(null, $criteria);
        $query->joinWith('Evento', $joinBehavior);

        return $this->getParticipantesRelatedByAnuladoPor($query, $con);
    }

    /**
     * Clears out the collCertificadoLoteCorrecaos collection
     *
     * This does not modify the database; however, it will remove any associated objects, causing
     * them to be refetched by subsequent calls to accessor method.
     *
     * @return $this
     * @see addCertificadoLoteCorrecaos()
     */
    public function clearCertificadoLoteCorrecaos()
    {
        $this->collCertificadoLoteCorrecaos = null; // important to set this to NULL since that means it is uninitialized

        return $this;
    }

    /**
     * Reset is the collCertificadoLoteCorrecaos collection loaded partially.
     *
     * @return void
     */
    public function resetPartialCertificadoLoteCorrecaos($v = true): void
    {
        $this->collCertificadoLoteCorrecaosPartial = $v;
    }

    /**
     * Initializes the collCertificadoLoteCorrecaos collection.
     *
     * By default this just sets the collCertificadoLoteCorrecaos collection to an empty array (like clearcollCertificadoLoteCorrecaos());
     * however, you may wish to override this method in your stub class to provide setting appropriate
     * to your application -- for example, setting the initial array to the values stored in database.
     *
     * @param bool $overrideExisting If set to true, the method call initializes
     *                                        the collection even if it is not empty
     *
     * @return void
     */
    public function initCertificadoLoteCorrecaos(bool $overrideExisting = true): void
    {
        if (null !== $this->collCertificadoLoteCorrecaos && !$overrideExisting) {
            return;
        }

        $collectionClassName = CertificadoLoteCorrecaoTableMap::getTableMap()->getCollectionClassName();

        $this->collCertificadoLoteCorrecaos = new $collectionClassName;
        $this->collCertificadoLoteCorrecaos->setModel('\Baja\Model\CertificadoLoteCorrecao');
    }

    /**
     * Gets an array of ChildCertificadoLoteCorrecao objects which contain a foreign key that references this object.
     *
     * If the $criteria is not null, it is used to always fetch the results from the database.
     * Otherwise the results are fetched from the database the first time, then cached.
     * Next time the same method is called without $criteria, the cached collection is returned.
     * If this ChildUser is new, it will return
     * an empty collection or the current collection; the criteria is ignored on a new object.
     *
     * @param Criteria $criteria optional Criteria object to narrow the query
     * @param ConnectionInterface $con optional connection object
     * @return ObjectCollection|ChildCertificadoLoteCorrecao[] List of ChildCertificadoLoteCorrecao objects
     * @phpstan-return ObjectCollection&\Traversable<ChildCertificadoLoteCorrecao> List of ChildCertificadoLoteCorrecao objects
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function getCertificadoLoteCorrecaos(?Criteria $criteria = null, ?ConnectionInterface $con = null)
    {
        $partial = $this->collCertificadoLoteCorrecaosPartial && !$this->isNew();
        if (null === $this->collCertificadoLoteCorrecaos || null !== $criteria || $partial) {
            if ($this->isNew()) {
                // return empty collection
                if (null === $this->collCertificadoLoteCorrecaos) {
                    $this->initCertificadoLoteCorrecaos();
                } else {
                    $collectionClassName = CertificadoLoteCorrecaoTableMap::getTableMap()->getCollectionClassName();

                    $collCertificadoLoteCorrecaos = new $collectionClassName;
                    $collCertificadoLoteCorrecaos->setModel('\Baja\Model\CertificadoLoteCorrecao');

                    return $collCertificadoLoteCorrecaos;
                }
            } else {
                $collCertificadoLoteCorrecaos = ChildCertificadoLoteCorrecaoQuery::create(null, $criteria)
                    ->filterByUser($this)
                    ->find($con);

                if (null !== $criteria) {
                    if (false !== $this->collCertificadoLoteCorrecaosPartial && count($collCertificadoLoteCorrecaos)) {
                        $this->initCertificadoLoteCorrecaos(false);

                        foreach ($collCertificadoLoteCorrecaos as $obj) {
                            if (false == $this->collCertificadoLoteCorrecaos->contains($obj)) {
                                $this->collCertificadoLoteCorrecaos->append($obj);
                            }
                        }

                        $this->collCertificadoLoteCorrecaosPartial = true;
                    }

                    return $collCertificadoLoteCorrecaos;
                }

                if ($partial && $this->collCertificadoLoteCorrecaos) {
                    foreach ($this->collCertificadoLoteCorrecaos as $obj) {
                        if ($obj->isNew()) {
                            $collCertificadoLoteCorrecaos[] = $obj;
                        }
                    }
                }

                $this->collCertificadoLoteCorrecaos = $collCertificadoLoteCorrecaos;
                $this->collCertificadoLoteCorrecaosPartial = false;
            }
        }

        return $this->collCertificadoLoteCorrecaos;
    }

    /**
     * Sets a collection of ChildCertificadoLoteCorrecao objects related by a one-to-many relationship
     * to the current object.
     * It will also schedule objects for deletion based on a diff between old objects (aka persisted)
     * and new objects from the given Propel collection.
     *
     * @param Collection $certificadoLoteCorrecaos A Propel collection.
     * @param ConnectionInterface $con Optional connection object
     * @return $this The current object (for fluent API support)
     */
    public function setCertificadoLoteCorrecaos(Collection $certificadoLoteCorrecaos, ?ConnectionInterface $con = null)
    {
        /** @var ChildCertificadoLoteCorrecao[] $certificadoLoteCorrecaosToDelete */
        $certificadoLoteCorrecaosToDelete = $this->getCertificadoLoteCorrecaos(new Criteria(), $con)->diff($certificadoLoteCorrecaos);


        $this->certificadoLoteCorrecaosScheduledForDeletion = $certificadoLoteCorrecaosToDelete;

        foreach ($certificadoLoteCorrecaosToDelete as $certificadoLoteCorrecaoRemoved) {
            $certificadoLoteCorrecaoRemoved->setUser(null);
        }

        $this->collCertificadoLoteCorrecaos = null;
        foreach ($certificadoLoteCorrecaos as $certificadoLoteCorrecao) {
            $this->addCertificadoLoteCorrecao($certificadoLoteCorrecao);
        }

        $this->collCertificadoLoteCorrecaos = $certificadoLoteCorrecaos;
        $this->collCertificadoLoteCorrecaosPartial = false;

        return $this;
    }

    /**
     * Returns the number of related CertificadoLoteCorrecao objects.
     *
     * @param Criteria $criteria
     * @param bool $distinct
     * @param ConnectionInterface $con
     * @return int Count of related CertificadoLoteCorrecao objects.
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function countCertificadoLoteCorrecaos(?Criteria $criteria = null, bool $distinct = false, ?ConnectionInterface $con = null): int
    {
        $partial = $this->collCertificadoLoteCorrecaosPartial && !$this->isNew();
        if (null === $this->collCertificadoLoteCorrecaos || null !== $criteria || $partial) {
            if ($this->isNew() && null === $this->collCertificadoLoteCorrecaos) {
                return 0;
            }

            if ($partial && !$criteria) {
                return count($this->getCertificadoLoteCorrecaos());
            }

            $query = ChildCertificadoLoteCorrecaoQuery::create(null, $criteria);
            if ($distinct) {
                $query->distinct();
            }

            return $query
                ->filterByUser($this)
                ->count($con);
        }

        return count($this->collCertificadoLoteCorrecaos);
    }

    /**
     * Method called to associate a ChildCertificadoLoteCorrecao object to this object
     * through the ChildCertificadoLoteCorrecao foreign key attribute.
     *
     * @param ChildCertificadoLoteCorrecao $l ChildCertificadoLoteCorrecao
     * @return $this The current object (for fluent API support)
     */
    public function addCertificadoLoteCorrecao(ChildCertificadoLoteCorrecao $l)
    {
        if ($this->collCertificadoLoteCorrecaos === null) {
            $this->initCertificadoLoteCorrecaos();
            $this->collCertificadoLoteCorrecaosPartial = true;
        }

        if (!$this->collCertificadoLoteCorrecaos->contains($l)) {
            $this->doAddCertificadoLoteCorrecao($l);

            if ($this->certificadoLoteCorrecaosScheduledForDeletion and $this->certificadoLoteCorrecaosScheduledForDeletion->contains($l)) {
                $this->certificadoLoteCorrecaosScheduledForDeletion->remove($this->certificadoLoteCorrecaosScheduledForDeletion->search($l));
            }
        }

        return $this;
    }

    /**
     * @param ChildCertificadoLoteCorrecao $certificadoLoteCorrecao The ChildCertificadoLoteCorrecao object to add.
     */
    protected function doAddCertificadoLoteCorrecao(ChildCertificadoLoteCorrecao $certificadoLoteCorrecao): void
    {
        $this->collCertificadoLoteCorrecaos[]= $certificadoLoteCorrecao;
        $certificadoLoteCorrecao->setUser($this);
    }

    /**
     * @param ChildCertificadoLoteCorrecao $certificadoLoteCorrecao The ChildCertificadoLoteCorrecao object to remove.
     * @return $this The current object (for fluent API support)
     */
    public function removeCertificadoLoteCorrecao(ChildCertificadoLoteCorrecao $certificadoLoteCorrecao)
    {
        if ($this->getCertificadoLoteCorrecaos()->contains($certificadoLoteCorrecao)) {
            $pos = $this->collCertificadoLoteCorrecaos->search($certificadoLoteCorrecao);
            $this->collCertificadoLoteCorrecaos->remove($pos);
            if (null === $this->certificadoLoteCorrecaosScheduledForDeletion) {
                $this->certificadoLoteCorrecaosScheduledForDeletion = clone $this->collCertificadoLoteCorrecaos;
                $this->certificadoLoteCorrecaosScheduledForDeletion->clear();
            }
            $this->certificadoLoteCorrecaosScheduledForDeletion[]= $certificadoLoteCorrecao;
            $certificadoLoteCorrecao->setUser(null);
        }

        return $this;
    }

    /**
     * Clears out the collCertificadoRequerimentos collection
     *
     * This does not modify the database; however, it will remove any associated objects, causing
     * them to be refetched by subsequent calls to accessor method.
     *
     * @return $this
     * @see addCertificadoRequerimentos()
     */
    public function clearCertificadoRequerimentos()
    {
        $this->collCertificadoRequerimentos = null; // important to set this to NULL since that means it is uninitialized

        return $this;
    }

    /**
     * Reset is the collCertificadoRequerimentos collection loaded partially.
     *
     * @return void
     */
    public function resetPartialCertificadoRequerimentos($v = true): void
    {
        $this->collCertificadoRequerimentosPartial = $v;
    }

    /**
     * Initializes the collCertificadoRequerimentos collection.
     *
     * By default this just sets the collCertificadoRequerimentos collection to an empty array (like clearcollCertificadoRequerimentos());
     * however, you may wish to override this method in your stub class to provide setting appropriate
     * to your application -- for example, setting the initial array to the values stored in database.
     *
     * @param bool $overrideExisting If set to true, the method call initializes
     *                                        the collection even if it is not empty
     *
     * @return void
     */
    public function initCertificadoRequerimentos(bool $overrideExisting = true): void
    {
        if (null !== $this->collCertificadoRequerimentos && !$overrideExisting) {
            return;
        }

        $collectionClassName = CertificadoRequerimentoTableMap::getTableMap()->getCollectionClassName();

        $this->collCertificadoRequerimentos = new $collectionClassName;
        $this->collCertificadoRequerimentos->setModel('\Baja\Model\CertificadoRequerimento');
    }

    /**
     * Gets an array of ChildCertificadoRequerimento objects which contain a foreign key that references this object.
     *
     * If the $criteria is not null, it is used to always fetch the results from the database.
     * Otherwise the results are fetched from the database the first time, then cached.
     * Next time the same method is called without $criteria, the cached collection is returned.
     * If this ChildUser is new, it will return
     * an empty collection or the current collection; the criteria is ignored on a new object.
     *
     * @param Criteria $criteria optional Criteria object to narrow the query
     * @param ConnectionInterface $con optional connection object
     * @return ObjectCollection|ChildCertificadoRequerimento[] List of ChildCertificadoRequerimento objects
     * @phpstan-return ObjectCollection&\Traversable<ChildCertificadoRequerimento> List of ChildCertificadoRequerimento objects
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function getCertificadoRequerimentos(?Criteria $criteria = null, ?ConnectionInterface $con = null)
    {
        $partial = $this->collCertificadoRequerimentosPartial && !$this->isNew();
        if (null === $this->collCertificadoRequerimentos || null !== $criteria || $partial) {
            if ($this->isNew()) {
                // return empty collection
                if (null === $this->collCertificadoRequerimentos) {
                    $this->initCertificadoRequerimentos();
                } else {
                    $collectionClassName = CertificadoRequerimentoTableMap::getTableMap()->getCollectionClassName();

                    $collCertificadoRequerimentos = new $collectionClassName;
                    $collCertificadoRequerimentos->setModel('\Baja\Model\CertificadoRequerimento');

                    return $collCertificadoRequerimentos;
                }
            } else {
                $collCertificadoRequerimentos = ChildCertificadoRequerimentoQuery::create(null, $criteria)
                    ->filterByUser($this)
                    ->find($con);

                if (null !== $criteria) {
                    if (false !== $this->collCertificadoRequerimentosPartial && count($collCertificadoRequerimentos)) {
                        $this->initCertificadoRequerimentos(false);

                        foreach ($collCertificadoRequerimentos as $obj) {
                            if (false == $this->collCertificadoRequerimentos->contains($obj)) {
                                $this->collCertificadoRequerimentos->append($obj);
                            }
                        }

                        $this->collCertificadoRequerimentosPartial = true;
                    }

                    return $collCertificadoRequerimentos;
                }

                if ($partial && $this->collCertificadoRequerimentos) {
                    foreach ($this->collCertificadoRequerimentos as $obj) {
                        if ($obj->isNew()) {
                            $collCertificadoRequerimentos[] = $obj;
                        }
                    }
                }

                $this->collCertificadoRequerimentos = $collCertificadoRequerimentos;
                $this->collCertificadoRequerimentosPartial = false;
            }
        }

        return $this->collCertificadoRequerimentos;
    }

    /**
     * Sets a collection of ChildCertificadoRequerimento objects related by a one-to-many relationship
     * to the current object.
     * It will also schedule objects for deletion based on a diff between old objects (aka persisted)
     * and new objects from the given Propel collection.
     *
     * @param Collection $certificadoRequerimentos A Propel collection.
     * @param ConnectionInterface $con Optional connection object
     * @return $this The current object (for fluent API support)
     */
    public function setCertificadoRequerimentos(Collection $certificadoRequerimentos, ?ConnectionInterface $con = null)
    {
        /** @var ChildCertificadoRequerimento[] $certificadoRequerimentosToDelete */
        $certificadoRequerimentosToDelete = $this->getCertificadoRequerimentos(new Criteria(), $con)->diff($certificadoRequerimentos);


        $this->certificadoRequerimentosScheduledForDeletion = $certificadoRequerimentosToDelete;

        foreach ($certificadoRequerimentosToDelete as $certificadoRequerimentoRemoved) {
            $certificadoRequerimentoRemoved->setUser(null);
        }

        $this->collCertificadoRequerimentos = null;
        foreach ($certificadoRequerimentos as $certificadoRequerimento) {
            $this->addCertificadoRequerimento($certificadoRequerimento);
        }

        $this->collCertificadoRequerimentos = $certificadoRequerimentos;
        $this->collCertificadoRequerimentosPartial = false;

        return $this;
    }

    /**
     * Returns the number of related CertificadoRequerimento objects.
     *
     * @param Criteria $criteria
     * @param bool $distinct
     * @param ConnectionInterface $con
     * @return int Count of related CertificadoRequerimento objects.
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function countCertificadoRequerimentos(?Criteria $criteria = null, bool $distinct = false, ?ConnectionInterface $con = null): int
    {
        $partial = $this->collCertificadoRequerimentosPartial && !$this->isNew();
        if (null === $this->collCertificadoRequerimentos || null !== $criteria || $partial) {
            if ($this->isNew() && null === $this->collCertificadoRequerimentos) {
                return 0;
            }

            if ($partial && !$criteria) {
                return count($this->getCertificadoRequerimentos());
            }

            $query = ChildCertificadoRequerimentoQuery::create(null, $criteria);
            if ($distinct) {
                $query->distinct();
            }

            return $query
                ->filterByUser($this)
                ->count($con);
        }

        return count($this->collCertificadoRequerimentos);
    }

    /**
     * Method called to associate a ChildCertificadoRequerimento object to this object
     * through the ChildCertificadoRequerimento foreign key attribute.
     *
     * @param ChildCertificadoRequerimento $l ChildCertificadoRequerimento
     * @return $this The current object (for fluent API support)
     */
    public function addCertificadoRequerimento(ChildCertificadoRequerimento $l)
    {
        if ($this->collCertificadoRequerimentos === null) {
            $this->initCertificadoRequerimentos();
            $this->collCertificadoRequerimentosPartial = true;
        }

        if (!$this->collCertificadoRequerimentos->contains($l)) {
            $this->doAddCertificadoRequerimento($l);

            if ($this->certificadoRequerimentosScheduledForDeletion and $this->certificadoRequerimentosScheduledForDeletion->contains($l)) {
                $this->certificadoRequerimentosScheduledForDeletion->remove($this->certificadoRequerimentosScheduledForDeletion->search($l));
            }
        }

        return $this;
    }

    /**
     * @param ChildCertificadoRequerimento $certificadoRequerimento The ChildCertificadoRequerimento object to add.
     */
    protected function doAddCertificadoRequerimento(ChildCertificadoRequerimento $certificadoRequerimento): void
    {
        $this->collCertificadoRequerimentos[]= $certificadoRequerimento;
        $certificadoRequerimento->setUser($this);
    }

    /**
     * @param ChildCertificadoRequerimento $certificadoRequerimento The ChildCertificadoRequerimento object to remove.
     * @return $this The current object (for fluent API support)
     */
    public function removeCertificadoRequerimento(ChildCertificadoRequerimento $certificadoRequerimento)
    {
        if ($this->getCertificadoRequerimentos()->contains($certificadoRequerimento)) {
            $pos = $this->collCertificadoRequerimentos->search($certificadoRequerimento);
            $this->collCertificadoRequerimentos->remove($pos);
            if (null === $this->certificadoRequerimentosScheduledForDeletion) {
                $this->certificadoRequerimentosScheduledForDeletion = clone $this->collCertificadoRequerimentos;
                $this->certificadoRequerimentosScheduledForDeletion->clear();
            }
            $this->certificadoRequerimentosScheduledForDeletion[]= $certificadoRequerimento;
            $certificadoRequerimento->setUser(null);
        }

        return $this;
    }


    /**
     * If this collection has already been initialized with
     * an identical criteria, it returns the collection.
     * Otherwise if this User is new, it will return
     * an empty collection; or if this User has previously
     * been saved, it will retrieve related CertificadoRequerimentos from storage.
     *
     * This method is protected by default in order to keep the public
     * api reasonable.  You can provide public methods for those you
     * actually need in User.
     *
     * @param Criteria $criteria optional Criteria object to narrow the query
     * @param ConnectionInterface $con optional connection object
     * @param string $joinBehavior optional join type to use (defaults to Criteria::LEFT_JOIN)
     * @return ObjectCollection|ChildCertificadoRequerimento[] List of ChildCertificadoRequerimento objects
     * @phpstan-return ObjectCollection&\Traversable<ChildCertificadoRequerimento}> List of ChildCertificadoRequerimento objects
     */
    public function getCertificadoRequerimentosJoinOriginal(?Criteria $criteria = null, ?ConnectionInterface $con = null, $joinBehavior = Criteria::LEFT_JOIN)
    {
        $query = ChildCertificadoRequerimentoQuery::create(null, $criteria);
        $query->joinWith('Original', $joinBehavior);

        return $this->getCertificadoRequerimentos($query, $con);
    }

    /**
     * Clears out the collConfigs collection
     *
     * This does not modify the database; however, it will remove any associated objects, causing
     * them to be refetched by subsequent calls to accessor method.
     *
     * @return $this
     * @see addConfigs()
     */
    public function clearConfigs()
    {
        $this->collConfigs = null; // important to set this to NULL since that means it is uninitialized

        return $this;
    }

    /**
     * Reset is the collConfigs collection loaded partially.
     *
     * @return void
     */
    public function resetPartialConfigs($v = true): void
    {
        $this->collConfigsPartial = $v;
    }

    /**
     * Initializes the collConfigs collection.
     *
     * By default this just sets the collConfigs collection to an empty array (like clearcollConfigs());
     * however, you may wish to override this method in your stub class to provide setting appropriate
     * to your application -- for example, setting the initial array to the values stored in database.
     *
     * @param bool $overrideExisting If set to true, the method call initializes
     *                                        the collection even if it is not empty
     *
     * @return void
     */
    public function initConfigs(bool $overrideExisting = true): void
    {
        if (null !== $this->collConfigs && !$overrideExisting) {
            return;
        }

        $collectionClassName = ConfigTableMap::getTableMap()->getCollectionClassName();

        $this->collConfigs = new $collectionClassName;
        $this->collConfigs->setModel('\Baja\Model\Config');
    }

    /**
     * Gets an array of ChildConfig objects which contain a foreign key that references this object.
     *
     * If the $criteria is not null, it is used to always fetch the results from the database.
     * Otherwise the results are fetched from the database the first time, then cached.
     * Next time the same method is called without $criteria, the cached collection is returned.
     * If this ChildUser is new, it will return
     * an empty collection or the current collection; the criteria is ignored on a new object.
     *
     * @param Criteria $criteria optional Criteria object to narrow the query
     * @param ConnectionInterface $con optional connection object
     * @return ObjectCollection|ChildConfig[] List of ChildConfig objects
     * @phpstan-return ObjectCollection&\Traversable<ChildConfig> List of ChildConfig objects
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function getConfigs(?Criteria $criteria = null, ?ConnectionInterface $con = null)
    {
        $partial = $this->collConfigsPartial && !$this->isNew();
        if (null === $this->collConfigs || null !== $criteria || $partial) {
            if ($this->isNew()) {
                // return empty collection
                if (null === $this->collConfigs) {
                    $this->initConfigs();
                } else {
                    $collectionClassName = ConfigTableMap::getTableMap()->getCollectionClassName();

                    $collConfigs = new $collectionClassName;
                    $collConfigs->setModel('\Baja\Model\Config');

                    return $collConfigs;
                }
            } else {
                $collConfigs = ChildConfigQuery::create(null, $criteria)
                    ->filterByUser($this)
                    ->find($con);

                if (null !== $criteria) {
                    if (false !== $this->collConfigsPartial && count($collConfigs)) {
                        $this->initConfigs(false);

                        foreach ($collConfigs as $obj) {
                            if (false == $this->collConfigs->contains($obj)) {
                                $this->collConfigs->append($obj);
                            }
                        }

                        $this->collConfigsPartial = true;
                    }

                    return $collConfigs;
                }

                if ($partial && $this->collConfigs) {
                    foreach ($this->collConfigs as $obj) {
                        if ($obj->isNew()) {
                            $collConfigs[] = $obj;
                        }
                    }
                }

                $this->collConfigs = $collConfigs;
                $this->collConfigsPartial = false;
            }
        }

        return $this->collConfigs;
    }

    /**
     * Sets a collection of ChildConfig objects related by a one-to-many relationship
     * to the current object.
     * It will also schedule objects for deletion based on a diff between old objects (aka persisted)
     * and new objects from the given Propel collection.
     *
     * @param Collection $configs A Propel collection.
     * @param ConnectionInterface $con Optional connection object
     * @return $this The current object (for fluent API support)
     */
    public function setConfigs(Collection $configs, ?ConnectionInterface $con = null)
    {
        /** @var ChildConfig[] $configsToDelete */
        $configsToDelete = $this->getConfigs(new Criteria(), $con)->diff($configs);


        $this->configsScheduledForDeletion = $configsToDelete;

        foreach ($configsToDelete as $configRemoved) {
            $configRemoved->setUser(null);
        }

        $this->collConfigs = null;
        foreach ($configs as $config) {
            $this->addConfig($config);
        }

        $this->collConfigs = $configs;
        $this->collConfigsPartial = false;

        return $this;
    }

    /**
     * Returns the number of related Config objects.
     *
     * @param Criteria $criteria
     * @param bool $distinct
     * @param ConnectionInterface $con
     * @return int Count of related Config objects.
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function countConfigs(?Criteria $criteria = null, bool $distinct = false, ?ConnectionInterface $con = null): int
    {
        $partial = $this->collConfigsPartial && !$this->isNew();
        if (null === $this->collConfigs || null !== $criteria || $partial) {
            if ($this->isNew() && null === $this->collConfigs) {
                return 0;
            }

            if ($partial && !$criteria) {
                return count($this->getConfigs());
            }

            $query = ChildConfigQuery::create(null, $criteria);
            if ($distinct) {
                $query->distinct();
            }

            return $query
                ->filterByUser($this)
                ->count($con);
        }

        return count($this->collConfigs);
    }

    /**
     * Method called to associate a ChildConfig object to this object
     * through the ChildConfig foreign key attribute.
     *
     * @param ChildConfig $l ChildConfig
     * @return $this The current object (for fluent API support)
     */
    public function addConfig(ChildConfig $l)
    {
        if ($this->collConfigs === null) {
            $this->initConfigs();
            $this->collConfigsPartial = true;
        }

        if (!$this->collConfigs->contains($l)) {
            $this->doAddConfig($l);

            if ($this->configsScheduledForDeletion and $this->configsScheduledForDeletion->contains($l)) {
                $this->configsScheduledForDeletion->remove($this->configsScheduledForDeletion->search($l));
            }
        }

        return $this;
    }

    /**
     * @param ChildConfig $config The ChildConfig object to add.
     */
    protected function doAddConfig(ChildConfig $config): void
    {
        $this->collConfigs[]= $config;
        $config->setUser($this);
    }

    /**
     * @param ChildConfig $config The ChildConfig object to remove.
     * @return $this The current object (for fluent API support)
     */
    public function removeConfig(ChildConfig $config)
    {
        if ($this->getConfigs()->contains($config)) {
            $pos = $this->collConfigs->search($config);
            $this->collConfigs->remove($pos);
            if (null === $this->configsScheduledForDeletion) {
                $this->configsScheduledForDeletion = clone $this->collConfigs;
                $this->configsScheduledForDeletion->clear();
            }
            $this->configsScheduledForDeletion[]= $config;
            $config->setUser(null);
        }

        return $this;
    }

    /**
     * Clears the current object, sets all attributes to their default values and removes
     * outgoing references as well as back-references (from other objects to this one. Results probably in a database
     * change of those foreign objects when you call `save` there).
     *
     * @return $this
     */
    public function clear()
    {
        $this->user_id = null;
        $this->username = null;
        $this->permissions = null;
        $this->permissions_unserialized = null;
        $this->last_login = null;
        $this->forum_user_id = null;
        $this->alreadyInSave = false;
        $this->clearAllReferences();
        $this->resetModified();
        $this->setNew(true);
        $this->setDeleted(false);

        return $this;
    }

    /**
     * Resets all references and back-references to other model objects or collections of model objects.
     *
     * This method is used to reset all php object references (not the actual reference in the database).
     * Necessary for object serialisation.
     *
     * @param bool $deep Whether to also clear the references on all referrer objects.
     * @return $this
     */
    public function clearAllReferences(bool $deep = false)
    {
        if ($deep) {
            if ($this->collParticipantesRelatedByCriadoPor) {
                foreach ($this->collParticipantesRelatedByCriadoPor as $o) {
                    $o->clearAllReferences($deep);
                }
            }
            if ($this->collParticipantesRelatedByAnuladoPor) {
                foreach ($this->collParticipantesRelatedByAnuladoPor as $o) {
                    $o->clearAllReferences($deep);
                }
            }
            if ($this->collCertificadoLoteCorrecaos) {
                foreach ($this->collCertificadoLoteCorrecaos as $o) {
                    $o->clearAllReferences($deep);
                }
            }
            if ($this->collCertificadoRequerimentos) {
                foreach ($this->collCertificadoRequerimentos as $o) {
                    $o->clearAllReferences($deep);
                }
            }
            if ($this->collConfigs) {
                foreach ($this->collConfigs as $o) {
                    $o->clearAllReferences($deep);
                }
            }
        } // if ($deep)

        $this->collParticipantesRelatedByCriadoPor = null;
        $this->collParticipantesRelatedByAnuladoPor = null;
        $this->collCertificadoLoteCorrecaos = null;
        $this->collCertificadoRequerimentos = null;
        $this->collConfigs = null;
        return $this;
    }

    /**
     * Return the string representation of this object
     *
     * @return string
     */
    public function __toString()
    {
        return (string) $this->exportTo(UserTableMap::DEFAULT_STRING_FORMAT);
    }

    /**
     * Code to be run before persisting the object
     * @param ConnectionInterface|null $con
     * @return bool
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
                return true;
    }

    /**
     * Code to be run after persisting the object
     * @param ConnectionInterface|null $con
     * @return void
     */
    public function postSave(?ConnectionInterface $con = null): void
    {
            }

    /**
     * Code to be run before inserting to database
     * @param ConnectionInterface|null $con
     * @return bool
     */
    public function preInsert(?ConnectionInterface $con = null): bool
    {
                return true;
    }

    /**
     * Code to be run after inserting to database
     * @param ConnectionInterface|null $con
     * @return void
     */
    public function postInsert(?ConnectionInterface $con = null): void
    {
            }

    /**
     * Code to be run before updating the object in database
     * @param ConnectionInterface|null $con
     * @return bool
     */
    public function preUpdate(?ConnectionInterface $con = null): bool
    {
                return true;
    }

    /**
     * Code to be run after updating the object in database
     * @param ConnectionInterface|null $con
     * @return void
     */
    public function postUpdate(?ConnectionInterface $con = null): void
    {
            }

    /**
     * Code to be run before deleting the object in database
     * @param ConnectionInterface|null $con
     * @return bool
     */
    public function preDelete(?ConnectionInterface $con = null): bool
    {
                return true;
    }

    /**
     * Code to be run after deleting the object in database
     * @param ConnectionInterface|null $con
     * @return void
     */
    public function postDelete(?ConnectionInterface $con = null): void
    {
            }


    /**
     * Derived method to catches calls to undefined methods.
     *
     * Provides magic import/export method support (fromXML()/toXML(), fromYAML()/toYAML(), etc.).
     * Allows to define default __call() behavior if you overwrite __call()
     *
     * @param string $name
     * @param mixed $params
     *
     * @return array|string
     */
    public function __call($name, $params)
    {
        if (0 === strpos($name, 'get')) {
            $virtualColumn = substr($name, 3);
            if ($this->hasVirtualColumn($virtualColumn)) {
                return $this->getVirtualColumn($virtualColumn);
            }

            $virtualColumn = lcfirst($virtualColumn);
            if ($this->hasVirtualColumn($virtualColumn)) {
                return $this->getVirtualColumn($virtualColumn);
            }
        }

        if (0 === strpos($name, 'from')) {
            $format = substr($name, 4);
            $inputData = $params[0];
            $keyType = $params[1] ?? TableMap::TYPE_PHPNAME;

            return $this->importFrom($format, $inputData, $keyType);
        }

        if (0 === strpos($name, 'to')) {
            $format = substr($name, 2);
            $includeLazyLoadColumns = $params[0] ?? true;
            $keyType = $params[1] ?? TableMap::TYPE_PHPNAME;

            return $this->exportTo($format, $includeLazyLoadColumns, $keyType);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method: %s.', $name));
    }

}
