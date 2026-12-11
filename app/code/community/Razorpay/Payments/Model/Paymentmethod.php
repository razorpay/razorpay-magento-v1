<?php

class Razorpay_Payments_Model_Paymentmethod extends Mage_Payment_Model_Method_Abstract
{
    const CHANNEL_NAME                  = 'Razorpay/Magento%s_%s/%s';

    const CURRENCY                      = 'INR';

    /**
     * The name of the method on magento
     */
    const METHOD_CODE                   = 'razorpay';

    /**
     * The version of this razorpay plugin
     */
    const VERSION                       = '1.2.1';

    const KEY_ID                        = 'key_id';
    const KEY_SECRET                    = 'key_secret';

    /**
     * The algorithm we use to encrypt our razorpay_signature
     */
    const SHA256                        = 'sha256';

    const RAZORPAY_PAYMENT_ID           = 'razorpay_payment_id';
    const RAZORPAY_ORDER_ID             = 'razorpay_order_id';
    const RAZORPAY_SIGNATURE            = 'razorpay_signature';

    protected $_code                    = self::METHOD_CODE;
    protected $_canOrder                = false;
    protected $_isInitializeNeeded      = false;
    protected $_isGateway               = true;
    protected $_canAuthorize            = true;
    protected $_canCapture              = false;
    protected $_canCapturePartial       = false;
    protected $_canRefund               = false;
    protected $_canVoid                 = false;
    protected $_canUseInternal          = true;
    protected $_canUseCheckout          = true;
    protected $_canRefundInvoicePartial = false;
    protected $_canUseForMultishipping  = false;

    /**
     * List of base currencies supported by the plugin
     * @var array
     */
    protected $supportedCurrencyCodes   = array('INR', 'USD');

    /**
     * Check method for processing with base currency
     *
     * @param string $currencyCode
     * @return boolean
     */
    public function canUseForCurrency($currencyCode)
    {
        if (in_array($currencyCode, $this->supportedCurrencyCodes, true))
        {
            return true;
        }

        return false;
    }

    public function getOrderPlaceRedirectUrl()
    {
        $url = Mage::getUrl('razorpay/checkout/index');

        return $url;
    }

    public function validateSignature()
    {
        $requestFields = Mage::app()->getRequest()->getPost();

        $session = Mage::getSingleton('checkout/session');
        $order = Mage::getModel('sales/order');
        $orderId = $session->getLastRealOrderId();
        $order->loadByIncrementId($orderId);

        if ((empty($orderId) === false) and 
            (empty($requestFields[self::RAZORPAY_PAYMENT_ID]) === false))
        {
            $amount = $order->getBaseGrandTotal();

            // STRIX-14454: only a freshly placed order expects this callback.
            // Without this a replay can resurrect an already-fulfilled or
            // administratively-closed order.
            $fulfillableStates = array(
                Mage_Sales_Model_Order::STATE_NEW,
                Mage_Sales_Model_Order::STATE_PENDING_PAYMENT,
            );

            if (!in_array($order->getState(), $fulfillableStates, true))
            {
                $this->updateOrderFailed($order, 'Razorpay callback rejected: order '
                    . $orderId . ' is in state ' . $order->getState()
                    . ', which does not expect a payment callback.');

                return false;
            }
            $currencyAmount = $order->getGrandTotal();

            $success = true;

            $errorMessage = 'Payment failed. Most probably user closed the popup.';

            try
            {
                $this->verifyPaymentSignature($requestFields);
            }
            catch (Exception $e)
            {
                $success = false;

                $errorMessage = 'Payment to Razorpay Failed. ' .  $e->getMessage();
            }

            // STRIX-14454: the HMAC proves the payment belongs to the Razorpay
            // order held in session -- NOT that it belongs to the Magento order
            // in LastRealOrderId. Bind the two before fulfilling, or a cheap
            // order's signature can settle an expensive one.
            if ($success === true)
            {
                $success = $this->verifyOrderBinding($order, $requestFields, $errorMessage);
            }

            if ($success === true)
            {
                $paymentId = $requestFields[self::RAZORPAY_PAYMENT_ID];

                $order->sendNewOrderEmail();
                $order->setState(Mage_Sales_Model_Order::STATE_PROCESSING, true);
                $order->addStatusHistoryComment('Payment Successful. Razorpay Payment Id:'.$paymentId);
                $order->setBaseTotalPaid($amount);
                $order->save();
            }
            else
            {
                $this->updateOrderFailed($order, $errorMessage);
            }
        }
        else
        {
            $success = false;

            $this->handleErrorCase($order, $orderId, $requestFields);
        }

        return $success;
    }

    /**
     * This method is to verify the razorpay payment signature sent across in the post body
     *
     * @param $requestFields
     * @throws Exception
     */
    protected function verifyPaymentSignature($requestFields)
    {
        $razorpayPaymentId = $requestFields[self::RAZORPAY_PAYMENT_ID];
        $razorpayOrderId   = Mage::getSingleton('core/session')->getRazorpayOrderID();
        $actualSignature   = $requestFields[self::RAZORPAY_SIGNATURE];

        $payload = $razorpayOrderId . '|' . $razorpayPaymentId;

        $secret = $this->getConfigData(self::KEY_SECRET);

        $expectedSignature = hash_hmac(self::SHA256, $payload, $secret);

        $verified = $this->hash_equals($actualSignature, $expectedSignature);

        if ($verified === false)
        {
            throw new Exception('Signature verification failed');
        }
    }

    /**
     * STRIX-14454: confirm the Razorpay order whose signature was verified
     * actually belongs to the Magento order being fulfilled.
     *
     * Checks, fail-closed:
     *   1. the callback's razorpay_order_id matches the server-held one;
     *   2. Razorpay's own record of that order matches this order's amount,
     *      currency and receipt.
     *
     * @param Mage_Sales_Model_Order $order
     * @param array $requestFields
     * @param string $errorMessage set on failure
     * @return bool
     */
    protected function verifyOrderBinding($order, $requestFields, &$errorMessage)
    {
        try
        {
            $razorpayOrderId = Mage::getSingleton('core/session')->getRazorpayOrderID();

            if (empty($razorpayOrderId) === true)
            {
                $errorMessage = 'Razorpay order reference missing from session.';

                return false;
            }

            if ((empty($requestFields[self::RAZORPAY_ORDER_ID]) === false) and
                ($this->hash_equals($requestFields[self::RAZORPAY_ORDER_ID], $razorpayOrderId) === false))
            {
                $errorMessage = 'Razorpay order id in the callback does not match the session.';

                return false;
            }

            $helper = Mage::helper('razorpay_payments');

            if ($helper->verifyOrderAmount($razorpayOrderId, $order) !== true)
            {
                $errorMessage = 'Razorpay order does not match the Magento order being fulfilled.';

                return false;
            }

            return true;
        }
        catch (Exception $e)
        {
            $errorMessage = 'Unable to verify the Razorpay order for this Magento order. '
                . $e->getMessage();

            return false;
        }
    }

    /**
     * Taken from https://stackoverflow.com/questions/10576827/secure-string-compare-function
     * under the MIT license
     *
     * @param $actualSignature
     * @param $expectedSignature
     * @return bool
     */
    protected function hash_equals($actualSignature, $expectedSignature)
    {
        if (function_exists('hash_equals'))
        {
            return hash_equals($actualSignature, $expectedSignature);
        }

        if (strlen($actualSignature) !== strlen($expectedSignature))
        {
            return false;
        }

        $result = 0;

        for ($i = 0; $i < strlen($actualSignature); $i++)
        {
            $result |= ord($actualSignature[$i]) ^ ord($expectedSignature[$i]);
        }

        return ($result == 0);
    }

    protected function handleErrorCase($order, $orderId, $requestFields)
    {
        if (empty($orderId) === true)
        {
            $errorMessage = 'An error occurred while processing the order';
        }
        else if (isset($requestFields['error']) === true)
        {
            $error = $requestFields['error'];

            $errorMessage = 'An error occurred. Description : ' 
            . $error['description'] 
            . '. Code : ' . $error['code'];

            if (isset($error['field']) === true)
            {
                $errorMessage .= '. Field : ' . $error['field'];
            }
        }

        $this->updateOrderFailed($order, $errorMessage);
    }

    protected function updateOrderFailed($order, $errorMessage)
    {
        $order->setState(Mage_Sales_Model_Order::STATE_CANCELED, true);
        $order->addStatusHistoryComment($errorMessage);
        $order->save();

        $this->updateInventory($order);   
    }

    protected function updateInventory($order)
    {
        $items = $order->getAllItems();

        foreach ($items as $item)
        {
            $item->cancel();
        }
    }

    public function getFields($order)
    {
        $helper = Mage::helper('razorpay_payments');

        $responseArray = $helper->createOrder($order);

        $responseArray['key_id'] = $this->getConfigData('key_id');
        $responseArray['merchant_name'] = $this->getConfigData('merchant_name');
        $responseArray['failure_url'] = Mage::getUrl('razorpay/checkout/failure');

        return $responseArray;
    }

    /**
     * Format param "channel" for transaction
     *
     * @return string
     */
    public function _getChannel()
    {
        $edition = 'CE';
        if (Mage::getEdition() == Mage::EDITION_ENTERPRISE)
        {
            $edition = 'EE';
        }
        return sprintf(self::CHANNEL_NAME, $edition, Mage::getVersion(), self::VERSION);
    }

    /**
     * Retrieve information from payment configuration
     *
     * @param string $field
     * @param int|string|null|Mage_Core_Model_Store $storeId
     *
     * @return mixed
     */
    public function getConfigData($field, $storeId = null)
    {
        if (null === $storeId)
        {
            if (Mage::app()->getStore()->isAdmin())
            {
                $storeId = Mage::getSingleton('adminhtml/session_quote')->getStoreId();
            }
            else
            {
                $storeId = $this->getStore();
            }
        }
        $path = 'payment/'.$this->getCode().'/'.$field;

        return Mage::getStoreConfig($path, $storeId);
    }
}
