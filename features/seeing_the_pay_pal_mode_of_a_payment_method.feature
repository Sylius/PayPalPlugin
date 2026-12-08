@managing_payment_methods
Feature: Seeing the PayPal mode of a payment method
    In order to know whether a PayPal payment method takes real payments
    As an Administrator
    I want to see the mode of a PayPal payment method while editing it

    Background:
        Given the store operates on a single channel in "United States"
        And the store allows paying with "PayPal" with "PayPal" factory name
        And I am logged in as an administrator

    @ui
    Scenario: Seeing the sandbox mode label of a PayPal payment method
        Given the store uses PayPal in sandbox mode
        When I want to modify the "PayPal" payment method
        Then it should be marked as working in sandbox mode

    @ui
    Scenario: Seeing the production mode label of a PayPal payment method
        Given the store uses PayPal in production mode
        When I want to modify the "PayPal" payment method
        Then it should be marked as working in production mode
