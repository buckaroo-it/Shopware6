const BRAND_NAMES = {
    afterpay: 'Riverty',
    afterpayacceptgiro: 'Riverty',
    afterpaydigiaccept: 'Riverty',
    alipay: 'Alipay',
    applepay: 'Apple Pay',
    bancontactmrcash: 'Bancontact',
    belfius: 'Belfius',
    billink: 'Billink',
    bizum: 'Bizum',
    blik: 'BLIK',
    capayable: 'in3',
    in3: 'in3',
    eps: 'EPS',
    googlepay: 'Google Pay',
    ideal: 'iDEAL | Wero',
    idealprocessing: 'iDEAL | Wero',
    idealqr: 'iDEAL QR',
    kbcpaymentbutton: 'KBC',
    klarna: 'Klarna',
    klarnakp: 'Klarna',
    klarnain: 'Klarna',
    mbway: 'MB WAY',
    multibanco: 'Multibanco',
    paybybank: 'PayByBank',
    payconiq: 'Payconiq',
    paypal: 'PayPal',
    payperemail: 'PayPerEmail',
    przelewy24: 'Przelewy24',
    swish: 'Swish',
    trustly: 'Trustly',
    twint: 'TWINT',
    wechatpay: 'WeChat Pay',
    wero: 'Wero',
    amex: 'American Express',
    cartebancaire: 'Carte Bancaire',
    cartebleuevisa: 'Carte Bleue',
    dankort: 'Dankort',
    maestro: 'Maestro',
    mastercard: 'Mastercard',
    nexi: 'Nexi',
    postepay: 'PostePay',
    visa: 'Visa',
    visaelectron: 'Visa Electron',
    vpay: 'V PAY',
};

const TRANSLATED_NAMES = {
    transfer: 'transfer',
    sepadirectdebit: 'sepaDirectDebit',
    creditcard: 'creditcard',
    creditcards: 'creditcard',
    giftcard: 'giftcard',
    giftcards: 'giftcard',
};

/** Readable name for a Buckaroo transaction method code, e.g. "ideal" or "transfer" */
export function getTransactionMethodName(code, translate) {
    if (typeof code !== 'string' || code === '') {
        return '';
    }

    const key = code.toLowerCase();

    if (BRAND_NAMES[key]) {
        return BRAND_NAMES[key];
    }

    if (TRANSLATED_NAMES[key]) {
        return translate(
            `buckaroo-payment.transactionHistory.methods.${TRANSLATED_NAMES[key]}`
        );
    }

    return code;
}
