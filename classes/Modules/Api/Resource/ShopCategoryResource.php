<?php

namespace Xentral\Modules\Api\Resource;

use DomainException;
use InvalidArgumentException;
use JsonException;
use LengthException;
use mysqli_sql_exception;
use OutOfBoundsException;
use Throwable;
use TypeError;
use Xentral\Components\Database\Exception\DatabaseExceptionInterface;
use Xentral\Components\WooCommerce\CategoryCommand;
use Xentral\Components\WooCommerce\CategoryCoupling;
use Xentral\Modules\Api\Error\ApiError;
use Xentral\Modules\Api\Exception\BadRequestException;
use Xentral\Modules\Api\Exception\ResourceNotFoundException;
use Xentral\Modules\Api\Exception\ServerErrorException;
use Xentral\Modules\Api\Http\Exception\HttpException;

/**
 * REST v1 Resource for the categories of a WooCommerce shop and their coupling with the ERP categories.
 * They are not stored in a table of their own, so the generic list and write methods are not available.
 */
class ShopCategoryResource extends AbstractResource
{
    protected function configure()
    {
    }

    /**
     * @param callable(CategoryCommand): array $call
     */
    public function run(int $shopId, callable $call): array
    {
        try {
            return $call(new CategoryCommand($this->db, $shopId));
        } catch (DatabaseExceptionInterface | mysqli_sql_exception $error) {
            CategoryCommand::log($error);
            if (CategoryCoupling::isConflict($error)) {
                throw new HttpException(
                    409,
                    'Eine andere Aenderung laeuft gerade. Es wurde nichts geaendert. Bitte erneut versuchen.',
                    ApiError::CODE_BAD_REQUEST,
                    $error
                );
            }
            throw new ServerErrorException('Datenbankfehler. Es wurde nichts geaendert.', ApiError::CODE_UNEXPECTED_ERROR, $error);
        } catch (OutOfBoundsException $error) {
            throw new ResourceNotFoundException($error->getMessage(), ApiError::CODE_RESOURCE_NOT_FOUND, $error);
        } catch (DomainException | InvalidArgumentException | LengthException $error) {
            throw new BadRequestException($error->getMessage(), ApiError::CODE_BAD_REQUEST, $error);
        } catch (JsonException | TypeError $error) {
            CategoryCommand::log($error);
            throw new ServerErrorException(
                'Die gespeicherten Shop-Daten sind beschaedigt. Es wurde nichts geaendert.',
                ApiError::CODE_UNEXPECTED_ERROR,
                $error
            );
        }
    }

    protected function selectAllQuery()
    {
        return false;
    }

    protected function selectOneQuery()
    {
        return false;
    }

    protected function selectIdsQuery()
    {
        return false;
    }

    protected function insertQuery()
    {
        return false;
    }

    protected function updateQuery()
    {
        return false;
    }

    protected function deleteQuery()
    {
        return false;
    }
}
