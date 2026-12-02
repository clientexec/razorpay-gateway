<?php
require_once 'modules/admin/models/GatewayPlugin.php';
require_once 'modules/billing/models/Invoice.php';
require_once 'modules/billing/models/class.gateway.plugin.php';

use Razorpay\Api\Api;

/**
* @package Plugins
*/
class PluginRazorpay extends GatewayPlugin
{
    function getVariables()
    {
        $variables = array (
            lang("Plugin Name") => array(
                "type"        => "hidden",
                "description" => lang("How CE sees this plugin (not to be confused with the Signup Name)"),
                "value"       => lang("Razorpay")
            ),
            lang("Key Id") => array(
                "type"        => "text",
                "description" => lang("Razorpay Key Id.<br><b>NOTE:</b> This Key Id is required if you have selected Razorpay as a payment gateway for any of your clients.<br>You can get it from <a href='https://dashboard.razorpay.com/#/app/keys' target='_blank'>here</a>"),
                "value"       => ""
            ),
            lang("Key Secret") => array(
                "type"        => "password",
                "description" => lang("Razorpay Key Secret shared during activation API Key.<br><b>NOTE:</b> This Key Secret is required if you have selected Razorpay as a payment gateway for any of your clients.<br>You can get it from <a href='https://dashboard.razorpay.com/#/app/keys' target='_blank'>here</a>"),
                "value"       => ""
            ),
            lang("Invoice After Signup") => array(
                "type"        => "yesno",
                "description" => lang("Select YES if you want an invoice sent to the client after signup is complete."),
                "value"       => "1"
            ),
            lang("Signup Name") => array(
                "type"        => "text",
                "description" => lang("Select the name to display in the signup process for this payment type. Example: eCheck or Credit Card."),
                "value"       => "Razorpay"
            ),
            lang('Razorpay Logo Image URL') => array (
                'type'        => 'text',
                'description' => lang('A relative or absolute URL pointing to a square image of your brand or product.</br>The recommended minimum size is 128x128px.</br>The recommended image types are .gif, .jpeg, and .png.</br>Leave this field empty to use the default image.'),
                'value'       => ''
            ),
            lang("Dummy Plugin") => array(
                "type"        => "hidden",
                "description" => lang("1 = Only used to specify a billing type for a client. 0 = full fledged plugin requiring complete functions"),
                "value"       => "0"
            ),
            lang("Auto Payment") => array(
                "type"        => "hidden",
                "description" => lang("No description"),
                "value"       => "0"
            ),
            lang('Form') => array (
                'type'        => 'hidden',
                'description' => lang('Has a form to be loaded?  1 = YES, 0 = NO'),
                'value'       => '1'
            ),
            lang("Check CVV2") => array(
                "type"        => "hidden",
                "description" => lang("Select YES if you want to accept CVV2 for this plugin."),
                "value"       => "0"
            )
        );
        return $variables;
    }

    function credit($params)
    {
        $params['refund'] = true;
        return $this->singlepayment($params);
    }

    function singlepayment($params)
    {
        $keyId = $params["plugin_razorpay_Key Id"];
        $keySecret = $params["plugin_razorpay_Key Secret"];
        $invoice_id = isset($params['invoiceNumber']) ? $params['invoiceNumber'] : 0;
        try {
            $api = new Api($keyId, $keySecret);
        } catch (Exception $e) {
            return $this->user->lang("There was an error with Razorpay.")." ".$e->getMessage();
        }

        if (isset($params['refund']) && $params['refund']) {
            $cPlugin = new Plugin($params['invoiceNumber'], 'razorpay', $this->user);
            $cPlugin->setAction('refund');

            try {
                $refundData = array(
                    'payment_id' => $params["invoiceRefundTransactionId"]
                );
                $razorpayRefund = $api->refund->create($refundData); // Creates refund for a payment
                $razorpayRefundId = $razorpayRefund['id'];

                $refund = $api->refund->fetch($razorpayRefundId); // Returns a particular refund
                $priceRefunded = sprintf("%01.2f", round(($refund->amount / 100), 2)); // paise in rupees
            } catch (Exception $e) {
                $error = 'Razorpay Error : ' . $e->getMessage();
                $transaction = "Refund rejected - Reason: ".$error;
                $cPlugin->PaymentRejected($transaction, false);
                return $transaction;
            }

            $cPlugin->m_TransactionID = $razorpayRefundId;
            $cPlugin->setAmount($priceRefunded);
            $cPlugin->PaymentAccepted($priceRefunded, "Razorpay refund of {$priceRefunded} was successfully processed.", $razorpayRefundId);
            return array('AMOUNT' => $priceRefunded);
        } else {
            $success = false;
            $error = 'Payment verification failed';
            $fields = isset($params['plugincustomfields']) && is_array($params['plugincustomfields']) ? $params['plugincustomfields'] : array();
            $razorpay_payment_id = isset($fields['razorpay_payment_id']) ? trim($fields['razorpay_payment_id']) : '';
            $razorpay_signature = isset($fields['razorpay_signature']) ? trim($fields['razorpay_signature']) : '';
            $cPlugin = new Plugin($invoice_id, 'razorpay', $this->user);
            $cPlugin->setAction('charge');

            try {
                if ($razorpay_payment_id === '' || $razorpay_signature === '') {
                    throw new Exception('Missing Razorpay payment credentials');
                }
                $isSignup = !empty($params['isSignup']);
                if ($isSignup) {
                    $session = isset($this->session) && $this->session instanceof Zend_Session_Namespace
                        ? $this->session : Zend_Registry::get('session');
                    $signupOrder = isset($session->razorpay_signup_order) ? $session->razorpay_signup_order : null;
                    if (!is_array($signupOrder) || empty($signupOrder['id']) || !empty($signupOrder['used'])) {
                        throw new Exception('No active Razorpay signup order');
                    }
                    $razorpayOrderId = (string)$signupOrder['id'];
                } else {
                    $invoice = new Invoice($invoice_id);
                    $razorpayOrderId = trim((string)$invoice->m_ProcessorID);
                }
                if ($razorpayOrderId === '' || strpos($razorpayOrderId, 'order_') !== 0) {
                    throw new Exception('No trusted Razorpay order is associated with this invoice');
                }
                $api->utility->verifyPaymentSignature(array(
                    'razorpay_order_id' => $razorpayOrderId,
                    'razorpay_payment_id' => $razorpay_payment_id,
                    'razorpay_signature' => $razorpay_signature
                ));
                if ($cPlugin->TransExists($razorpay_payment_id)) {
                    throw new Exception('Razorpay payment has already been processed');
                }
                $payment = $api->payment->fetch($razorpay_payment_id);
                if ((string)$payment->order_id !== $razorpayOrderId) {
                    throw new Exception('Payment belongs to another order');
                }
                if (isset($params['currency']) && strtoupper((string)$payment->currency) !== strtoupper((string)$params['currency'])) {
                    throw new Exception('Payment currency mismatch');
                }
                $order = $api->order->fetch($razorpayOrderId);
                if ((string)$order->currency !== (string)$payment->currency ||
                    (int)$order->amount !== (int)$payment->amount ||
                    (int)$payment->amount <= 0) {
                    throw new Exception('Payment amount does not match the order');
                }
                if ($isSignup) {
                    if ((int)$signupOrder['amount'] !== (int)$order->amount ||
                        strtoupper((string)$signupOrder['currency']) !== strtoupper((string)$order->currency)) {
                        throw new Exception('Signup order amount or currency mismatch');
                    }
                    if (!isset($params['invoiceTotal']) ||
                        (int)round((float)$params['invoiceTotal'] * 100) !== (int)$signupOrder['amount']) {
                        throw new Exception('Signup total changed; a new Razorpay order is required');
                    }
                }
                if ($payment->status === 'authorized') {
                    $payment->capture(array('amount' => $payment->amount, 'currency' => $payment->currency));
                    $payment = $api->payment->fetch($razorpay_payment_id);
                }
                if ($payment->status !== 'captured' ||
                    (string)$payment->order_id !== $razorpayOrderId ||
                    (int)$payment->amount !== (int)$order->amount) {
                    throw new Exception('Payment is not captured or does not match the order');
                }
                if ($cPlugin->TransExists($razorpay_payment_id)) {
                    throw new Exception('Razorpay payment has already been processed');
                }
                $pricePaid = sprintf('%01.2f', $payment->amount / 100);
                $cPlugin->m_TransactionID = $razorpay_payment_id;
                $cPlugin->setAmount($pricePaid);
                $cPlugin->PaymentAccepted($pricePaid, "Razorpay Payment of {$pricePaid} was accepted", $razorpay_payment_id);
                if ($isSignup) {
                    $signupOrder['used'] = true;
                    $session->razorpay_signup_order = $signupOrder;
                }
                $success = true;
            } catch (Exception $e) {
                $error = 'Razorpay Error : ' . $e->getMessage();
                $cPlugin->PaymentRejected('Payment rejected - Reason: ' . $error, false);
            }

            //Need to check to see if user is coming from signup
            if ($params['isSignup'] == 1) {
                if ($this->settings->get('Signup Completion URL') != '') {
                    if ($success === true) {
                        $returnURL = $this->settings->get('Signup Completion URL').'?success=1';
                    } else {
                        $returnURL = $this->settings->get('Signup Completion URL');
                    }
                } else {
                    if ($success === true) {
                        $returnURL = CE_Lib::getSoftwareURL()."/order.php?step=complete&pass=1";
                    } else {
                        $returnURL = CE_Lib::getSoftwareURL()."/order.php?step=3";
                    }
                }
            } else {
                if ($success === true) {
                    $returnURL = CE_Lib::getSoftwareURL()."/index.php?fuse=billing&paid=1&controller=invoice&view=invoice&id=".$invoice_id;
                } else {
                    $returnURL = CE_Lib::getSoftwareURL()."/index.php?fuse=billing&cancel=1&controller=invoice&view=invoice&id=".$invoice_id;
                }
            }

            header("Location: " . $returnURL);
        }
    }

    public function getForm($args)
    {
        $keyId = $this->getVariable('Key Id');
        $keySecret = $this->getVariable('Key Secret');

        if ($args['from'] == 'paymentmethod' || $keyId == '' || $keySecret == '') {
            return '';
        }

        try {
            $api = new Api($keyId, $keySecret);

            $amount = (int)round((float)$args['invoiceBalanceDue'] * 100);

            if ($amount <= 0 || empty($args['currency'])) {
                throw new Exception('Invalid Razorpay order amount or currency');
            }
            $orderData = array(
                'receipt' => $args['from'] == 'signup' ? uniqid('ce_', true) : (string)$args['invoiceId'],
                'amount' => $amount,
                'currency' => $args['currency']
            );
            $razorpayOrder = $api->order->create($orderData);
            $razorpayOrderId = $razorpayOrder['id'];

            if ($args['from'] == 'signup') {
                $session = isset($this->session) && $this->session instanceof Zend_Session_Namespace
                    ? $this->session : Zend_Registry::get('session');
                $session->razorpay_signup_order = array(
                    'id' => $razorpayOrderId,
                    'amount' => $amount,
                    'currency' => $args['currency'],
                    'used' => false
                );
            } else {
                $invoice = new Invoice($args['invoiceId']);
                $invoice->SetProcessorID($razorpayOrderId);
            }
        } catch (Exception $e) {
            return $this->user->lang("There was an error with Razorpay.")." ".$e->getMessage();
        }

        $this->view->invoiceId = $args['invoiceId'];
        $this->view->keyId = $keyId;
        $this->view->currency = $args['currency'];
        $this->view->amount = $amount;
        $this->view->logoImage = $this->getVariable('Razorpay Logo Image URL');
        if ($this->view->logoImage == '') {
            $SoftwareURL = mb_substr(CE_Lib::getSoftwareURL(), -1, 1) == "//" ? CE_Lib::getSoftwareURL() : CE_Lib::getSoftwareURL()."/";
            $this->view->logoImage = $SoftwareURL.'plugins/gateways/razorpay/logo.png';
        }
        $this->view->companyName = $this->settings->get("Company Name");
        $this->view->razorpayOrderId = $razorpayOrderId;

        $this->view->from = $args['from'];
        $this->view->termsConditions = $args['termsConditions'];
        // The client being charged. On the pay-by-link page this is the invoice owner, not the logged-out visitor
        $this->view->gatewayCustomer = $this->user;

        return $this->view->render('form.phtml');
    }
}
