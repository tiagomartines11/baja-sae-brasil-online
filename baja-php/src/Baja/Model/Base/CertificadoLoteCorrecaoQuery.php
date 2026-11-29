<?php

namespace Baja\Model\Base;

use \Exception;
use \PDO;
use Baja\Model\CertificadoLoteCorrecao as ChildCertificadoLoteCorrecao;
use Baja\Model\CertificadoLoteCorrecaoQuery as ChildCertificadoLoteCorrecaoQuery;
use Baja\Model\Map\CertificadoLoteCorrecaoTableMap;
use Propel\Runtime\Propel;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveQuery\ModelJoin;
use Propel\Runtime\Collection\Collection;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;

/**
 * Base class that represents a query for the `certificado_lote_correcao` table.
 *
 * @method     ChildCertificadoLoteCorrecaoQuery orderByCorrecaoId($order = Criteria::ASC) Order by the correcao_id column
 * @method     ChildCertificadoLoteCorrecaoQuery orderByLoteId($order = Criteria::ASC) Order by the lote_id column
 * @method     ChildCertificadoLoteCorrecaoQuery orderByDocumentoOriginal($order = Criteria::ASC) Order by the documento_original column
 * @method     ChildCertificadoLoteCorrecaoQuery orderByCpfCorrigido($order = Criteria::ASC) Order by the cpf_corrigido column
 * @method     ChildCertificadoLoteCorrecaoQuery orderByLinhas($order = Criteria::ASC) Order by the linhas column
 * @method     ChildCertificadoLoteCorrecaoQuery orderByCriadoPor($order = Criteria::ASC) Order by the criado_por column
 * @method     ChildCertificadoLoteCorrecaoQuery orderByCriadoEm($order = Criteria::ASC) Order by the criado_em column
 *
 * @method     ChildCertificadoLoteCorrecaoQuery groupByCorrecaoId() Group by the correcao_id column
 * @method     ChildCertificadoLoteCorrecaoQuery groupByLoteId() Group by the lote_id column
 * @method     ChildCertificadoLoteCorrecaoQuery groupByDocumentoOriginal() Group by the documento_original column
 * @method     ChildCertificadoLoteCorrecaoQuery groupByCpfCorrigido() Group by the cpf_corrigido column
 * @method     ChildCertificadoLoteCorrecaoQuery groupByLinhas() Group by the linhas column
 * @method     ChildCertificadoLoteCorrecaoQuery groupByCriadoPor() Group by the criado_por column
 * @method     ChildCertificadoLoteCorrecaoQuery groupByCriadoEm() Group by the criado_em column
 *
 * @method     ChildCertificadoLoteCorrecaoQuery leftJoin($relation) Adds a LEFT JOIN clause to the query
 * @method     ChildCertificadoLoteCorrecaoQuery rightJoin($relation) Adds a RIGHT JOIN clause to the query
 * @method     ChildCertificadoLoteCorrecaoQuery innerJoin($relation) Adds a INNER JOIN clause to the query
 *
 * @method     ChildCertificadoLoteCorrecaoQuery leftJoinWith($relation) Adds a LEFT JOIN clause and with to the query
 * @method     ChildCertificadoLoteCorrecaoQuery rightJoinWith($relation) Adds a RIGHT JOIN clause and with to the query
 * @method     ChildCertificadoLoteCorrecaoQuery innerJoinWith($relation) Adds a INNER JOIN clause and with to the query
 *
 * @method     ChildCertificadoLoteCorrecaoQuery leftJoinUser($relationAlias = null) Adds a LEFT JOIN clause to the query using the User relation
 * @method     ChildCertificadoLoteCorrecaoQuery rightJoinUser($relationAlias = null) Adds a RIGHT JOIN clause to the query using the User relation
 * @method     ChildCertificadoLoteCorrecaoQuery innerJoinUser($relationAlias = null) Adds a INNER JOIN clause to the query using the User relation
 *
 * @method     ChildCertificadoLoteCorrecaoQuery joinWithUser($joinType = Criteria::INNER_JOIN) Adds a join clause and with to the query using the User relation
 *
 * @method     ChildCertificadoLoteCorrecaoQuery leftJoinWithUser() Adds a LEFT JOIN clause and with to the query using the User relation
 * @method     ChildCertificadoLoteCorrecaoQuery rightJoinWithUser() Adds a RIGHT JOIN clause and with to the query using the User relation
 * @method     ChildCertificadoLoteCorrecaoQuery innerJoinWithUser() Adds a INNER JOIN clause and with to the query using the User relation
 *
 * @method     \Baja\Model\UserQuery endUse() Finalizes a secondary criteria and merges it with its primary Criteria
 *
 * @method     ChildCertificadoLoteCorrecao|null findOne(?ConnectionInterface $con = null) Return the first ChildCertificadoLoteCorrecao matching the query
 * @method     ChildCertificadoLoteCorrecao findOneOrCreate(?ConnectionInterface $con = null) Return the first ChildCertificadoLoteCorrecao matching the query, or a new ChildCertificadoLoteCorrecao object populated from the query conditions when no match is found
 *
 * @method     ChildCertificadoLoteCorrecao|null findOneByCorrecaoId(int $correcao_id) Return the first ChildCertificadoLoteCorrecao filtered by the correcao_id column
 * @method     ChildCertificadoLoteCorrecao|null findOneByLoteId(string $lote_id) Return the first ChildCertificadoLoteCorrecao filtered by the lote_id column
 * @method     ChildCertificadoLoteCorrecao|null findOneByDocumentoOriginal(string $documento_original) Return the first ChildCertificadoLoteCorrecao filtered by the documento_original column
 * @method     ChildCertificadoLoteCorrecao|null findOneByCpfCorrigido(string $cpf_corrigido) Return the first ChildCertificadoLoteCorrecao filtered by the cpf_corrigido column
 * @method     ChildCertificadoLoteCorrecao|null findOneByLinhas(string $linhas) Return the first ChildCertificadoLoteCorrecao filtered by the linhas column
 * @method     ChildCertificadoLoteCorrecao|null findOneByCriadoPor(int $criado_por) Return the first ChildCertificadoLoteCorrecao filtered by the criado_por column
 * @method     ChildCertificadoLoteCorrecao|null findOneByCriadoEm(string $criado_em) Return the first ChildCertificadoLoteCorrecao filtered by the criado_em column
 *
 * @method     ChildCertificadoLoteCorrecao requirePk($key, ?ConnectionInterface $con = null) Return the ChildCertificadoLoteCorrecao by primary key and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 * @method     ChildCertificadoLoteCorrecao requireOne(?ConnectionInterface $con = null) Return the first ChildCertificadoLoteCorrecao matching the query and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 *
 * @method     ChildCertificadoLoteCorrecao requireOneByCorrecaoId(int $correcao_id) Return the first ChildCertificadoLoteCorrecao filtered by the correcao_id column and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 * @method     ChildCertificadoLoteCorrecao requireOneByLoteId(string $lote_id) Return the first ChildCertificadoLoteCorrecao filtered by the lote_id column and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 * @method     ChildCertificadoLoteCorrecao requireOneByDocumentoOriginal(string $documento_original) Return the first ChildCertificadoLoteCorrecao filtered by the documento_original column and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 * @method     ChildCertificadoLoteCorrecao requireOneByCpfCorrigido(string $cpf_corrigido) Return the first ChildCertificadoLoteCorrecao filtered by the cpf_corrigido column and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 * @method     ChildCertificadoLoteCorrecao requireOneByLinhas(string $linhas) Return the first ChildCertificadoLoteCorrecao filtered by the linhas column and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 * @method     ChildCertificadoLoteCorrecao requireOneByCriadoPor(int $criado_por) Return the first ChildCertificadoLoteCorrecao filtered by the criado_por column and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 * @method     ChildCertificadoLoteCorrecao requireOneByCriadoEm(string $criado_em) Return the first ChildCertificadoLoteCorrecao filtered by the criado_em column and throws \Propel\Runtime\Exception\EntityNotFoundException when not found
 *
 * @method     ChildCertificadoLoteCorrecao[]|Collection find(?ConnectionInterface $con = null) Return ChildCertificadoLoteCorrecao objects based on current ModelCriteria
 * @psalm-method Collection&\Traversable<ChildCertificadoLoteCorrecao> find(?ConnectionInterface $con = null) Return ChildCertificadoLoteCorrecao objects based on current ModelCriteria
 *
 * @method     ChildCertificadoLoteCorrecao[]|Collection findByCorrecaoId(int|array<int> $correcao_id) Return ChildCertificadoLoteCorrecao objects filtered by the correcao_id column
 * @psalm-method Collection&\Traversable<ChildCertificadoLoteCorrecao> findByCorrecaoId(int|array<int> $correcao_id) Return ChildCertificadoLoteCorrecao objects filtered by the correcao_id column
 * @method     ChildCertificadoLoteCorrecao[]|Collection findByLoteId(string|array<string> $lote_id) Return ChildCertificadoLoteCorrecao objects filtered by the lote_id column
 * @psalm-method Collection&\Traversable<ChildCertificadoLoteCorrecao> findByLoteId(string|array<string> $lote_id) Return ChildCertificadoLoteCorrecao objects filtered by the lote_id column
 * @method     ChildCertificadoLoteCorrecao[]|Collection findByDocumentoOriginal(string|array<string> $documento_original) Return ChildCertificadoLoteCorrecao objects filtered by the documento_original column
 * @psalm-method Collection&\Traversable<ChildCertificadoLoteCorrecao> findByDocumentoOriginal(string|array<string> $documento_original) Return ChildCertificadoLoteCorrecao objects filtered by the documento_original column
 * @method     ChildCertificadoLoteCorrecao[]|Collection findByCpfCorrigido(string|array<string> $cpf_corrigido) Return ChildCertificadoLoteCorrecao objects filtered by the cpf_corrigido column
 * @psalm-method Collection&\Traversable<ChildCertificadoLoteCorrecao> findByCpfCorrigido(string|array<string> $cpf_corrigido) Return ChildCertificadoLoteCorrecao objects filtered by the cpf_corrigido column
 * @method     ChildCertificadoLoteCorrecao[]|Collection findByLinhas(string|array<string> $linhas) Return ChildCertificadoLoteCorrecao objects filtered by the linhas column
 * @psalm-method Collection&\Traversable<ChildCertificadoLoteCorrecao> findByLinhas(string|array<string> $linhas) Return ChildCertificadoLoteCorrecao objects filtered by the linhas column
 * @method     ChildCertificadoLoteCorrecao[]|Collection findByCriadoPor(int|array<int> $criado_por) Return ChildCertificadoLoteCorrecao objects filtered by the criado_por column
 * @psalm-method Collection&\Traversable<ChildCertificadoLoteCorrecao> findByCriadoPor(int|array<int> $criado_por) Return ChildCertificadoLoteCorrecao objects filtered by the criado_por column
 * @method     ChildCertificadoLoteCorrecao[]|Collection findByCriadoEm(string|array<string> $criado_em) Return ChildCertificadoLoteCorrecao objects filtered by the criado_em column
 * @psalm-method Collection&\Traversable<ChildCertificadoLoteCorrecao> findByCriadoEm(string|array<string> $criado_em) Return ChildCertificadoLoteCorrecao objects filtered by the criado_em column
 *
 * @method     ChildCertificadoLoteCorrecao[]|\Propel\Runtime\Util\PropelModelPager paginate($page = 1, $maxPerPage = 10, ?ConnectionInterface $con = null) Issue a SELECT query based on the current ModelCriteria and uses a page and a maximum number of results per page to compute an offset and a limit
 * @psalm-method \Propel\Runtime\Util\PropelModelPager&\Traversable<ChildCertificadoLoteCorrecao> paginate($page = 1, $maxPerPage = 10, ?ConnectionInterface $con = null) Issue a SELECT query based on the current ModelCriteria and uses a page and a maximum number of results per page to compute an offset and a limit
 */
abstract class CertificadoLoteCorrecaoQuery extends ModelCriteria
{
    protected $entityNotFoundExceptionClass = '\\Propel\\Runtime\\Exception\\EntityNotFoundException';

    /**
     * Initializes internal state of \Baja\Model\Base\CertificadoLoteCorrecaoQuery object.
     *
     * @param string $dbName The database name
     * @param string $modelName The phpName of a model, e.g. 'Book'
     * @param string $modelAlias The alias for the model in this query, e.g. 'b'
     */
    public function __construct($dbName = 'resultados', $modelName = '\\Baja\\Model\\CertificadoLoteCorrecao', $modelAlias = null)
    {
        parent::__construct($dbName, $modelName, $modelAlias);
    }

    /**
     * Returns a new ChildCertificadoLoteCorrecaoQuery object.
     *
     * @param string $modelAlias The alias of a model in the query
     * @param Criteria $criteria Optional Criteria to build the query from
     *
     * @return ChildCertificadoLoteCorrecaoQuery
     */
    public static function create(?string $modelAlias = null, ?Criteria $criteria = null): Criteria
    {
        if ($criteria instanceof ChildCertificadoLoteCorrecaoQuery) {
            return $criteria;
        }
        $query = new ChildCertificadoLoteCorrecaoQuery();
        if (null !== $modelAlias) {
            $query->setModelAlias($modelAlias);
        }
        if ($criteria instanceof Criteria) {
            $query->mergeWith($criteria);
        }

        return $query;
    }

    /**
     * Find object by primary key.
     * Propel uses the instance pool to skip the database if the object exists.
     * Go fast if the query is untouched.
     *
     * <code>
     * $obj  = $c->findPk(12, $con);
     * </code>
     *
     * @param mixed $key Primary key to use for the query
     * @param ConnectionInterface $con an optional connection object
     *
     * @return ChildCertificadoLoteCorrecao|array|mixed the result, formatted by the current formatter
     */
    public function findPk($key, ?ConnectionInterface $con = null)
    {
        if ($key === null) {
            return null;
        }

        if ($con === null) {
            $con = Propel::getServiceContainer()->getReadConnection(CertificadoLoteCorrecaoTableMap::DATABASE_NAME);
        }

        $this->basePreSelect($con);

        if (
            $this->formatter || $this->modelAlias || $this->with || $this->select
            || $this->selectColumns || $this->asColumns || $this->selectModifiers
            || $this->map || $this->having || $this->joins
        ) {
            return $this->findPkComplex($key, $con);
        }

        if ((null !== ($obj = CertificadoLoteCorrecaoTableMap::getInstanceFromPool(null === $key || is_scalar($key) || is_callable([$key, '__toString']) ? (string) $key : $key)))) {
            // the object is already in the instance pool
            return $obj;
        }

        return $this->findPkSimple($key, $con);
    }

    /**
     * Find object by primary key using raw SQL to go fast.
     * Bypass doSelect() and the object formatter by using generated code.
     *
     * @param mixed $key Primary key to use for the query
     * @param ConnectionInterface $con A connection object
     *
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return ChildCertificadoLoteCorrecao A model object, or null if the key is not found
     */
    protected function findPkSimple($key, ConnectionInterface $con)
    {
        $sql = 'SELECT correcao_id, lote_id, documento_original, cpf_corrigido, linhas, criado_por, criado_em FROM certificado_lote_correcao WHERE correcao_id = :p0';
        try {
            $stmt = $con->prepare($sql);
            $stmt->bindValue(':p0', $key, PDO::PARAM_INT);
            $stmt->execute();
        } catch (Exception $e) {
            Propel::log($e->getMessage(), Propel::LOG_ERR);
            throw new PropelException(sprintf('Unable to execute SELECT statement [%s]', $sql), 0, $e);
        }
        $obj = null;
        if ($row = $stmt->fetch(\PDO::FETCH_NUM)) {
            /** @var ChildCertificadoLoteCorrecao $obj */
            $obj = new ChildCertificadoLoteCorrecao();
            $obj->hydrate($row);
            CertificadoLoteCorrecaoTableMap::addInstanceToPool($obj, null === $key || is_scalar($key) || is_callable([$key, '__toString']) ? (string) $key : $key);
        }
        $stmt->closeCursor();

        return $obj;
    }

    /**
     * Find object by primary key.
     *
     * @param mixed $key Primary key to use for the query
     * @param ConnectionInterface $con A connection object
     *
     * @return ChildCertificadoLoteCorrecao|array|mixed the result, formatted by the current formatter
     */
    protected function findPkComplex($key, ConnectionInterface $con)
    {
        // As the query uses a PK condition, no limit(1) is necessary.
        $criteria = $this->isKeepQuery() ? clone $this : $this;
        $dataFetcher = $criteria
            ->filterByPrimaryKey($key)
            ->doSelect($con);

        return $criteria->getFormatter()->init($criteria)->formatOne($dataFetcher);
    }

    /**
     * Find objects by primary key
     * <code>
     * $objs = $c->findPks(array(12, 56, 832), $con);
     * </code>
     * @param array $keys Primary keys to use for the query
     * @param ConnectionInterface $con an optional connection object
     *
     * @return Collection|array|mixed the list of results, formatted by the current formatter
     */
    public function findPks($keys, ?ConnectionInterface $con = null)
    {
        if (null === $con) {
            $con = Propel::getServiceContainer()->getReadConnection($this->getDbName());
        }
        $this->basePreSelect($con);
        $criteria = $this->isKeepQuery() ? clone $this : $this;
        $dataFetcher = $criteria
            ->filterByPrimaryKeys($keys)
            ->doSelect($con);

        return $criteria->getFormatter()->init($criteria)->format($dataFetcher);
    }

    /**
     * Filter the query by primary key
     *
     * @param mixed $key Primary key to use for the query
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByPrimaryKey($key)
    {

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID, $key, Criteria::EQUAL);

        return $this;
    }

    /**
     * Filter the query by a list of primary keys
     *
     * @param array|int $keys The list of primary key to use for the query
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByPrimaryKeys($keys)
    {

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID, $keys, Criteria::IN);

        return $this;
    }

    /**
     * Filter the query on the correcao_id column
     *
     * Example usage:
     * <code>
     * $query->filterByCorrecaoId(1234); // WHERE correcao_id = 1234
     * $query->filterByCorrecaoId(array(12, 34)); // WHERE correcao_id IN (12, 34)
     * $query->filterByCorrecaoId(array('min' => 12)); // WHERE correcao_id > 12
     * </code>
     *
     * @param mixed $correcaoId The value to use as filter.
     *              Use scalar values for equality.
     *              Use array values for in_array() equivalent.
     *              Use associative array('min' => $minValue, 'max' => $maxValue) for intervals.
     * @param string|null $comparison Operator to use for the column comparison, defaults to Criteria::EQUAL
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByCorrecaoId($correcaoId = null, ?string $comparison = null)
    {
        if (is_array($correcaoId)) {
            $useMinMax = false;
            if (isset($correcaoId['min'])) {
                $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID, $correcaoId['min'], Criteria::GREATER_EQUAL);
                $useMinMax = true;
            }
            if (isset($correcaoId['max'])) {
                $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID, $correcaoId['max'], Criteria::LESS_EQUAL);
                $useMinMax = true;
            }
            if ($useMinMax) {
                return $this;
            }
            if (null === $comparison) {
                $comparison = Criteria::IN;
            }
        }

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID, $correcaoId, $comparison);

        return $this;
    }

    /**
     * Filter the query on the lote_id column
     *
     * Example usage:
     * <code>
     * $query->filterByLoteId('fooValue');   // WHERE lote_id = 'fooValue'
     * $query->filterByLoteId('%fooValue%', Criteria::LIKE); // WHERE lote_id LIKE '%fooValue%'
     * $query->filterByLoteId(['foo', 'bar']); // WHERE lote_id IN ('foo', 'bar')
     * </code>
     *
     * @param string|string[] $loteId The value to use as filter.
     * @param string|null $comparison Operator to use for the column comparison, defaults to Criteria::EQUAL
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByLoteId($loteId = null, ?string $comparison = null)
    {
        if (null === $comparison) {
            if (is_array($loteId)) {
                $comparison = Criteria::IN;
            }
        }

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_LOTE_ID, $loteId, $comparison);

        return $this;
    }

    /**
     * Filter the query on the documento_original column
     *
     * Example usage:
     * <code>
     * $query->filterByDocumentoOriginal('fooValue');   // WHERE documento_original = 'fooValue'
     * $query->filterByDocumentoOriginal('%fooValue%', Criteria::LIKE); // WHERE documento_original LIKE '%fooValue%'
     * $query->filterByDocumentoOriginal(['foo', 'bar']); // WHERE documento_original IN ('foo', 'bar')
     * </code>
     *
     * @param string|string[] $documentoOriginal The value to use as filter.
     * @param string|null $comparison Operator to use for the column comparison, defaults to Criteria::EQUAL
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByDocumentoOriginal($documentoOriginal = null, ?string $comparison = null)
    {
        if (null === $comparison) {
            if (is_array($documentoOriginal)) {
                $comparison = Criteria::IN;
            }
        }

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_DOCUMENTO_ORIGINAL, $documentoOriginal, $comparison);

        return $this;
    }

    /**
     * Filter the query on the cpf_corrigido column
     *
     * Example usage:
     * <code>
     * $query->filterByCpfCorrigido('fooValue');   // WHERE cpf_corrigido = 'fooValue'
     * $query->filterByCpfCorrigido('%fooValue%', Criteria::LIKE); // WHERE cpf_corrigido LIKE '%fooValue%'
     * $query->filterByCpfCorrigido(['foo', 'bar']); // WHERE cpf_corrigido IN ('foo', 'bar')
     * </code>
     *
     * @param string|string[] $cpfCorrigido The value to use as filter.
     * @param string|null $comparison Operator to use for the column comparison, defaults to Criteria::EQUAL
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByCpfCorrigido($cpfCorrigido = null, ?string $comparison = null)
    {
        if (null === $comparison) {
            if (is_array($cpfCorrigido)) {
                $comparison = Criteria::IN;
            }
        }

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CPF_CORRIGIDO, $cpfCorrigido, $comparison);

        return $this;
    }

    /**
     * Filter the query on the linhas column
     *
     * Example usage:
     * <code>
     * $query->filterByLinhas('fooValue');   // WHERE linhas = 'fooValue'
     * $query->filterByLinhas('%fooValue%', Criteria::LIKE); // WHERE linhas LIKE '%fooValue%'
     * $query->filterByLinhas(['foo', 'bar']); // WHERE linhas IN ('foo', 'bar')
     * </code>
     *
     * @param string|string[] $linhas The value to use as filter.
     * @param string|null $comparison Operator to use for the column comparison, defaults to Criteria::EQUAL
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByLinhas($linhas = null, ?string $comparison = null)
    {
        if (null === $comparison) {
            if (is_array($linhas)) {
                $comparison = Criteria::IN;
            }
        }

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_LINHAS, $linhas, $comparison);

        return $this;
    }

    /**
     * Filter the query on the criado_por column
     *
     * Example usage:
     * <code>
     * $query->filterByCriadoPor(1234); // WHERE criado_por = 1234
     * $query->filterByCriadoPor(array(12, 34)); // WHERE criado_por IN (12, 34)
     * $query->filterByCriadoPor(array('min' => 12)); // WHERE criado_por > 12
     * </code>
     *
     * @see       filterByUser()
     *
     * @param mixed $criadoPor The value to use as filter.
     *              Use scalar values for equality.
     *              Use array values for in_array() equivalent.
     *              Use associative array('min' => $minValue, 'max' => $maxValue) for intervals.
     * @param string|null $comparison Operator to use for the column comparison, defaults to Criteria::EQUAL
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByCriadoPor($criadoPor = null, ?string $comparison = null)
    {
        if (is_array($criadoPor)) {
            $useMinMax = false;
            if (isset($criadoPor['min'])) {
                $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR, $criadoPor['min'], Criteria::GREATER_EQUAL);
                $useMinMax = true;
            }
            if (isset($criadoPor['max'])) {
                $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR, $criadoPor['max'], Criteria::LESS_EQUAL);
                $useMinMax = true;
            }
            if ($useMinMax) {
                return $this;
            }
            if (null === $comparison) {
                $comparison = Criteria::IN;
            }
        }

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR, $criadoPor, $comparison);

        return $this;
    }

    /**
     * Filter the query on the criado_em column
     *
     * Example usage:
     * <code>
     * $query->filterByCriadoEm('2011-03-14'); // WHERE criado_em = '2011-03-14'
     * $query->filterByCriadoEm('now'); // WHERE criado_em = '2011-03-14'
     * $query->filterByCriadoEm(array('max' => 'yesterday')); // WHERE criado_em > '2011-03-13'
     * </code>
     *
     * @param mixed $criadoEm The value to use as filter.
     *              Values can be integers (unix timestamps), DateTime objects, or strings.
     *              Empty strings are treated as NULL.
     *              Use scalar values for equality.
     *              Use array values for in_array() equivalent.
     *              Use associative array('min' => $minValue, 'max' => $maxValue) for intervals.
     * @param string|null $comparison Operator to use for the column comparison, defaults to Criteria::EQUAL
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByCriadoEm($criadoEm = null, ?string $comparison = null)
    {
        if (is_array($criadoEm)) {
            $useMinMax = false;
            if (isset($criadoEm['min'])) {
                $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CRIADO_EM, $criadoEm['min'], Criteria::GREATER_EQUAL);
                $useMinMax = true;
            }
            if (isset($criadoEm['max'])) {
                $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CRIADO_EM, $criadoEm['max'], Criteria::LESS_EQUAL);
                $useMinMax = true;
            }
            if ($useMinMax) {
                return $this;
            }
            if (null === $comparison) {
                $comparison = Criteria::IN;
            }
        }

        $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CRIADO_EM, $criadoEm, $comparison);

        return $this;
    }

    /**
     * Filter the query by a related \Baja\Model\User object
     *
     * @param \Baja\Model\User|ObjectCollection $user The related object(s) to use as filter
     * @param string|null $comparison Operator to use for the column comparison, defaults to Criteria::EQUAL
     *
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return $this The current query, for fluid interface
     */
    public function filterByUser($user, ?string $comparison = null)
    {
        if ($user instanceof \Baja\Model\User) {
            return $this
                ->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR, $user->getUserId(), $comparison);
        } elseif ($user instanceof ObjectCollection) {
            if (null === $comparison) {
                $comparison = Criteria::IN;
            }

            $this
                ->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CRIADO_POR, $user->toKeyValue('PrimaryKey', 'UserId'), $comparison);

            return $this;
        } else {
            throw new PropelException('filterByUser() only accepts arguments of type \Baja\Model\User or Collection');
        }
    }

    /**
     * Adds a JOIN clause to the query using the User relation
     *
     * @param string|null $relationAlias Optional alias for the relation
     * @param string|null $joinType Accepted values are null, 'left join', 'right join', 'inner join'
     *
     * @return $this The current query, for fluid interface
     */
    public function joinUser(?string $relationAlias = null, ?string $joinType = Criteria::LEFT_JOIN)
    {
        $tableMap = $this->getTableMap();
        $relationMap = $tableMap->getRelation('User');

        // create a ModelJoin object for this join
        $join = new ModelJoin();
        $join->setJoinType($joinType);
        $join->setRelationMap($relationMap, $this->useAliasInSQL ? $this->getModelAlias() : null, $relationAlias);
        if ($previousJoin = $this->getPreviousJoin()) {
            $join->setPreviousJoin($previousJoin);
        }

        // add the ModelJoin to the current object
        if ($relationAlias) {
            $this->addAlias($relationAlias, $relationMap->getRightTable()->getName());
            $this->addJoinObject($join, $relationAlias);
        } else {
            $this->addJoinObject($join, 'User');
        }

        return $this;
    }

    /**
     * Use the User relation User object
     *
     * @see useQuery()
     *
     * @param string $relationAlias optional alias for the relation,
     *                                   to be used as main alias in the secondary query
     * @param string $joinType Accepted values are null, 'left join', 'right join', 'inner join'
     *
     * @return \Baja\Model\UserQuery A secondary query class using the current class as primary query
     */
    public function useUserQuery($relationAlias = null, $joinType = Criteria::LEFT_JOIN)
    {
        return $this
            ->joinUser($relationAlias, $joinType)
            ->useQuery($relationAlias ? $relationAlias : 'User', '\Baja\Model\UserQuery');
    }

    /**
     * Use the User relation User object
     *
     * @param callable(\Baja\Model\UserQuery):\Baja\Model\UserQuery $callable A function working on the related query
     *
     * @param string|null $relationAlias optional alias for the relation
     *
     * @param string|null $joinType Accepted values are null, 'left join', 'right join', 'inner join'
     *
     * @return $this
     */
    public function withUserQuery(
        callable $callable,
        string $relationAlias = null,
        ?string $joinType = Criteria::LEFT_JOIN
    ) {
        $relatedQuery = $this->useUserQuery(
            $relationAlias,
            $joinType
        );
        $callable($relatedQuery);
        $relatedQuery->endUse();

        return $this;
    }

    /**
     * Use the relation to User table for an EXISTS query.
     *
     * @see \Propel\Runtime\ActiveQuery\ModelCriteria::useExistsQuery()
     *
     * @param string|null $modelAlias sets an alias for the nested query
     * @param string|null $queryClass Allows to use a custom query class for the exists query, like ExtendedBookQuery::class
     * @param string $typeOfExists Either ExistsQueryCriterion::TYPE_EXISTS or ExistsQueryCriterion::TYPE_NOT_EXISTS
     *
     * @return \Baja\Model\UserQuery The inner query object of the EXISTS statement
     */
    public function useUserExistsQuery($modelAlias = null, $queryClass = null, $typeOfExists = 'EXISTS')
    {
        /** @var $q \Baja\Model\UserQuery */
        $q = $this->useExistsQuery('User', $modelAlias, $queryClass, $typeOfExists);
        return $q;
    }

    /**
     * Use the relation to User table for a NOT EXISTS query.
     *
     * @see useUserExistsQuery()
     *
     * @param string|null $modelAlias sets an alias for the nested query
     * @param string|null $queryClass Allows to use a custom query class for the exists query, like ExtendedBookQuery::class
     *
     * @return \Baja\Model\UserQuery The inner query object of the NOT EXISTS statement
     */
    public function useUserNotExistsQuery($modelAlias = null, $queryClass = null)
    {
        /** @var $q \Baja\Model\UserQuery */
        $q = $this->useExistsQuery('User', $modelAlias, $queryClass, 'NOT EXISTS');
        return $q;
    }

    /**
     * Use the relation to User table for an IN query.
     *
     * @see \Propel\Runtime\ActiveQuery\ModelCriteria::useInQuery()
     *
     * @param string|null $modelAlias sets an alias for the nested query
     * @param string|null $queryClass Allows to use a custom query class for the IN query, like ExtendedBookQuery::class
     * @param string $typeOfIn Criteria::IN or Criteria::NOT_IN
     *
     * @return \Baja\Model\UserQuery The inner query object of the IN statement
     */
    public function useInUserQuery($modelAlias = null, $queryClass = null, $typeOfIn = 'IN')
    {
        /** @var $q \Baja\Model\UserQuery */
        $q = $this->useInQuery('User', $modelAlias, $queryClass, $typeOfIn);
        return $q;
    }

    /**
     * Use the relation to User table for a NOT IN query.
     *
     * @see useUserInQuery()
     *
     * @param string|null $modelAlias sets an alias for the nested query
     * @param string|null $queryClass Allows to use a custom query class for the NOT IN query, like ExtendedBookQuery::class
     *
     * @return \Baja\Model\UserQuery The inner query object of the NOT IN statement
     */
    public function useNotInUserQuery($modelAlias = null, $queryClass = null)
    {
        /** @var $q \Baja\Model\UserQuery */
        $q = $this->useInQuery('User', $modelAlias, $queryClass, 'NOT IN');
        return $q;
    }

    /**
     * Exclude object from result
     *
     * @param ChildCertificadoLoteCorrecao $certificadoLoteCorrecao Object to remove from the list of results
     *
     * @return $this The current query, for fluid interface
     */
    public function prune($certificadoLoteCorrecao = null)
    {
        if ($certificadoLoteCorrecao) {
            $this->addUsingAlias(CertificadoLoteCorrecaoTableMap::COL_CORRECAO_ID, $certificadoLoteCorrecao->getCorrecaoId(), Criteria::NOT_EQUAL);
        }

        return $this;
    }

    /**
     * Deletes all rows from the certificado_lote_correcao table.
     *
     * @param ConnectionInterface $con the connection to use
     * @return int The number of affected rows (if supported by underlying database driver).
     */
    public function doDeleteAll(?ConnectionInterface $con = null): int
    {
        if (null === $con) {
            $con = Propel::getServiceContainer()->getWriteConnection(CertificadoLoteCorrecaoTableMap::DATABASE_NAME);
        }

        // use transaction because $criteria could contain info
        // for more than one table or we could emulating ON DELETE CASCADE, etc.
        return $con->transaction(function () use ($con) {
            $affectedRows = 0; // initialize var to track total num of affected rows
            $affectedRows += parent::doDeleteAll($con);
            // Because this db requires some delete cascade/set null emulation, we have to
            // clear the cached instance *after* the emulation has happened (since
            // instances get re-added by the select statement contained therein).
            CertificadoLoteCorrecaoTableMap::clearInstancePool();
            CertificadoLoteCorrecaoTableMap::clearRelatedInstancePool();

            return $affectedRows;
        });
    }

    /**
     * Performs a DELETE on the database based on the current ModelCriteria
     *
     * @param ConnectionInterface $con the connection to use
     * @return int The number of affected rows (if supported by underlying database driver).  This includes CASCADE-related rows
     *                         if supported by native driver or if emulated using Propel.
     * @throws \Propel\Runtime\Exception\PropelException Any exceptions caught during processing will be
     *                         rethrown wrapped into a PropelException.
     */
    public function delete(?ConnectionInterface $con = null): int
    {
        if (null === $con) {
            $con = Propel::getServiceContainer()->getWriteConnection(CertificadoLoteCorrecaoTableMap::DATABASE_NAME);
        }

        $criteria = $this;

        // Set the correct dbName
        $criteria->setDbName(CertificadoLoteCorrecaoTableMap::DATABASE_NAME);

        // use transaction because $criteria could contain info
        // for more than one table or we could emulating ON DELETE CASCADE, etc.
        return $con->transaction(function () use ($con, $criteria) {
            $affectedRows = 0; // initialize var to track total num of affected rows

            CertificadoLoteCorrecaoTableMap::removeInstanceFromPool($criteria);

            $affectedRows += ModelCriteria::delete($con);
            CertificadoLoteCorrecaoTableMap::clearRelatedInstancePool();

            return $affectedRows;
        });
    }

}
