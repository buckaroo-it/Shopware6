import template from './buckaroo-payment-detail.html.twig';
import './buckaroo-payment-detail.scss';
import { getTransactionMethodName } from '../../../../utils/transaction-method';
import { getAdminLocale } from '../../../../utils/admin-locale';

const { Component, Context } = Shopware;
const Criteria = Shopware.Data.Criteria;

Component.register('buckaroo-payment-detail', {
    template,

    mixins: [Shopware.Mixin.getByName('notification')],

    inject: [
        'acl',
        'repositoryFactory',
        'BuckarooPaymentService',
        'systemConfigApiService',
    ],

    data() {
        return {
            config: {},
            buckaroo_refund_amount: '0',
            buckaroo_refund_total_amount: '0',
            currency: 'EUR',
            isRefundPossible: true,
            isCapturePossible: false,
            isPaylinkAvailable: false,
            isPaylinkVisible: false,
            paylinkMessage: '',
            paylink: '',
            isLoading: false,
            order: false,
            buckarooTransactions: null,
            orderItems: [],
            transactionsToRefund: [],
            relatedResources: [],
            isAuthorized: false,
            isKlarnaMor: false,
            fulfillmentMessage: '',
            fulfillmentStatus: null,
        };
    },

    computed: {
        orderItemsColumns() {
            return [
                {
                    property: 'name',
                    label: this.$tc('buckaroo-payment.orderItems.types.name'),
                    allowResize: false,
                    primary: true,
                    inlineEdit: true,
                    multiLine: true,
                },
                {
                    property: 'quantity',
                    label: this.$tc(
                        'buckaroo-payment.orderItems.types.quantity'
                    ),
                    rawData: true,
                    align: 'right',
                },
                {
                    property: 'totalAmount',
                    label: this.$tc(
                        'buckaroo-payment.orderItems.types.totalAmount'
                    ),
                    rawData: true,
                    align: 'right',
                },
            ];
        },

        transactionsToRefundColumns() {
            return [
                {
                    property: 'transaction_method',
                    rawData: true,
                },
                {
                    property: 'amount',
                    rawData: true,
                },
            ];
        },

        relatedResourceColumns() {
            return [
                {
                    property: 'created_at',
                    label: this.$tc(
                        'buckaroo-payment.transactionHistory.types.created_at'
                    ),
                    rawData: true,
                },
                {
                    property: 'total',
                    label: this.$tc(
                        'buckaroo-payment.transactionHistory.types.total'
                    ),
                    rawData: true,
                },
                {
                    property: 'shipping_costs',
                    label: this.$tc(
                        'buckaroo-payment.transactionHistory.types.shipping_costs'
                    ),
                    rawData: true,
                },
                {
                    property: 'total_excluding_vat',
                    label: this.$tc(
                        'buckaroo-payment.transactionHistory.types.total_excluding_vat'
                    ),
                    rawData: true,
                },
                {
                    property: 'vat',
                    label: this.$tc(
                        'buckaroo-payment.transactionHistory.types.vat'
                    ),
                    rawData: true,
                },
                {
                    property: 'transaction_key',
                    label: this.$tc(
                        'buckaroo-payment.transactionHistory.types.transaction_key'
                    ),
                    rawData: true,
                },
                {
                    property: 'transaction_method',
                    label: this.$tc(
                        'buckaroo-payment.transactionHistory.types.transaction_method'
                    ),
                    rawData: true,
                },
                {
                    property: 'statuscode',
                    label: this.$tc(
                        'buckaroo-payment.transactionHistory.types.statuscode'
                    ),
                    rawData: true,
                },
            ];
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        transactionMethodName(code) {
            return getTransactionMethodName(code, (key) => this.$t(key));
        },

        orderItemName(item) {
            const keys = {
                shipping:
                    'buckaroo-payment.transactionHistory.types.shipping_costs',
                buckarooFee: 'buckaroo-payment.fee',
                vat: 'buckaroo-payment.transactionHistory.types.vat',
            };

            return keys[item.id] ? this.$t(keys[item.id]) : item.name;
        },

        formatVatRates(rates) {
            if (!Array.isArray(rates) || rates.length === 0) {
                return '';
            }

            const numberFormat = new Intl.NumberFormat(
                getAdminLocale(this.$i18n),
                { maximumFractionDigits: 2 }
            );

            return rates
                .map((rate) =>
                    this.$t('buckaroo-payment.transactionHistory.vatRate', {
                        rate: numberFormat.format(rate),
                    })
                )
                .join(' / ');
        },

        recalculateOrderItems() {
            this.buckaroo_refund_amount = 0;
            for (const key in this.orderItems) {
                this.orderItems[key]['totalAmount'] = parseFloat(
                    parseFloat(this.orderItems[key]['unitPrice']) *
                        parseFloat(this.orderItems[key]['quantity'] || 0)
                ).toFixed(2);
                this.buckaroo_refund_amount = parseFloat(
                    parseFloat(this.buckaroo_refund_amount) +
                        parseFloat(this.orderItems[key]['totalAmount'])
                ).toFixed(2);
            }
        },
        recalculateRefundItems() {
            this.buckaroo_refund_total_amount = 0;
            for (const key in this.transactionsToRefund) {
                if (this.transactionsToRefund[key]['amount']) {
                    this.buckaroo_refund_total_amount = parseFloat(
                        parseFloat(this.buckaroo_refund_total_amount) +
                            parseFloat(this.transactionsToRefund[key]['amount'])
                    ).toFixed(2);
                }
            }
        },

        getCustomRefundEnabledEl() {
            return document.getElementById('buckaroo_custom_refund_enabled');
        },

        getCustomRefundAmountEl() {
            return document.getElementById('buckaroo_custom_refund_amount');
        },

        toggleCustomRefund() {
            if (
                this.getCustomRefundEnabledEl() &&
                this.getCustomRefundAmountEl()
            ) {
                this.getCustomRefundAmountEl().disabled =
                    !this.getCustomRefundEnabledEl().checked;
            }
        },

        getCustomRefundAmount() {
            if (
                this.getCustomRefundEnabledEl() &&
                this.getCustomRefundAmountEl() &&
                this.getCustomRefundEnabledEl().checked
            ) {
                return this.getCustomRefundAmountEl().value;
            }
            return 0;
        },

        createdComponent() {
            const orderId = this.$route.params.id;

            const configLoaded = this.systemConfigApiService
                .getValues('BuckarooPayments.config', null)
                .then((values) => {
                    this.config = values;
                })
                .catch((errorResponse) => {
                    console.error('errorResponse', errorResponse);
                });

            const orderRepository = this.repositoryFactory.create('order');
            const orderCriteria = new Criteria(1, 1);

            this.orderId = orderId;
            orderCriteria
                .addAssociation('transactions.paymentMethod')
                .addAssociation('transactions');

            orderCriteria
                .getAssociation('transactions')
                .addSorting(Criteria.sort('createdAt'));

            Promise.all([
                orderRepository.get(orderId, Context.api, orderCriteria),
                configLoaded,
            ]).then(([order]) => {
                this.checkedIsAuthorized(order);
                // customFields only holds the current content language; translated falls back to the system language
                const paymentMethod = order.transactions?.last()?.paymentMethod;
                const rawBuckarooKey =
                    paymentMethod?.translated?.customFields?.buckaroo_key ??
                    paymentMethod?.customFields?.buckaroo_key;
                const buckarooKey =
                    typeof rawBuckarooKey === 'string'
                        ? rawBuckarooKey.toLowerCase()
                        : '';

                this.isCapturePossible =
                    !!buckarooKey &&
                    ([
                        'klarnakp',
                        'billink',
                        'afterpay',
                        'klarna',
                        'wero',
                    ].includes(buckarooKey) ||
                        this.isAfterpayCapturePossible(order));

                this.isKlarnaMor = buckarooKey === 'klarna';

                this.isPaylinkVisible = this.isPaylinkAvailable =
                    this.getConfigValue('paylinkEnabled') &&
                    order.stateMachineState &&
                    order.stateMachineState.technicalName &&
                    order.stateMachineState.technicalName == 'open' &&
                    order.transactions &&
                    order.transactions.last().stateMachineState.technicalName ==
                        'open';
            });

            this.BuckarooPaymentService.getBuckarooTransaction(orderId)
                .then((response) => {
                    this.orderItems = [];
                    this.transactionsToRefund = [];
                    this.relatedResources = [];

                    this.$emit('loading-change', false);

                    if (
                        response.orderItems &&
                        Array.isArray(response.orderItems)
                    ) {
                        response.orderItems.forEach((element) => {
                            this.orderItems.push({
                                id: element.id,
                                name: element.name,
                                quantity: element.quantity,
                                quantityMax: element.quantity,
                                unitPrice: element.unitPrice.value,
                                totalAmount: element.totalAmount.value,
                                variations: element.variations || [],
                            });
                        });
                    }

                    // Use backend-calculated total (single source of truth)
                    this.buckaroo_refund_amount = response.refundTotals
                        ? response.refundTotals.totalAmount
                        : 0;
                    this.currency = response.refundTotals
                        ? response.refundTotals.currency
                        : 'EUR';

                    if (
                        response.transactionsToRefund &&
                        Array.isArray(response.transactionsToRefund)
                    ) {
                        response.transactionsToRefund.forEach((element) => {
                            this.transactionsToRefund.push({
                                id: element.id,
                                transactions: element.transactions,
                                amount: element.total,
                                amountMax: element.total,
                                currency: element.currency,
                                transaction_method: element.transaction_method,
                                logo: element.transaction_method
                                    ? element.logo
                                    : null,
                            });
                            this.currency = element.currency;
                        });
                    }
                    this.recalculateRefundItems();

                    if (
                        response.transactions &&
                        Array.isArray(response.transactions)
                    ) {
                        response.transactions.forEach((element) => {
                            this.relatedResources.push({
                                id: element.id,
                                transaction_key: element.transaction,
                                total: element.total,
                                total_excluding_vat:
                                    element.total_excluding_vat,
                                shipping_costs: element.shipping_costs,
                                vat_rates: element.vat_rates,
                                transaction_method: element.transaction_method,
                                logo: element.transaction_method
                                    ? element.logo
                                    : null,
                                created_at: element.created_at,
                                statuscode: element.statuscode,
                            });
                        });
                    }
                })
                .catch((errorResponse) => {
                    console.error('errorResponse', errorResponse);
                });
        },

        isAfterpayCapturePossible(order) {
            return order?.customFields?.buckaroo_is_authorize === true;
        },

        checkedIsAuthorized(order) {
            this.isAuthorized =
                order?.transactions?.last()?.stateMachineState
                    ?.technicalName === 'authorized';
        },

        refundOrder(transaction) {
            this.isRefundPossible = false;
            this.BuckarooPaymentService.refundPayment(
                transaction,
                this.transactionsToRefund,
                this.orderItems,
                this.getCustomRefundAmount()
            )
                .then((response) => {
                    for (const key in response) {
                        const params = {
                            amount: String(response[key].amount || '').trim(),
                        };
                        if (response[key].status) {
                            this.createNotificationSuccess({
                                title: this.$tc(
                                    'buckaroo-payment.settingsForm.titleSuccess'
                                ),
                                message: this.translateResponseMessage(
                                    response[key].message,
                                    params
                                ),
                            });
                        } else {
                            this.createNotificationError({
                                title: this.$tc(
                                    'buckaroo-payment.settingsForm.titleError'
                                ),
                                message: this.translateResponseMessage(
                                    response[key].message,
                                    params
                                ),
                            });
                        }
                    }
                    this.isRefundPossible = true;
                    this.createdComponent();
                })
                .catch((errorResponse) => {
                    this.createNotificationError({
                        title: this.$tc(
                            'buckaroo-payment.settingsForm.titleError'
                        ),
                        message: this.getErrorResponseMessage(errorResponse),
                    });
                    this.isRefundPossible = true;
                });
        },

        createPaylink(transaction) {
            this.isPaylinkAvailable = false;
            this.BuckarooPaymentService.createPaylink(
                transaction,
                this.transactionsToRefund,
                this.orderItems
            )
                .then((response) => {
                    if (response.status) {
                        this.paylinkMessage = `${this.translateResponseMessage(response.message)}${response.paylinkhref}`;
                        this.paylink = response.paylink;
                        this.createNotificationSuccess({
                            title: this.$tc(
                                'buckaroo-payment.settingsForm.titleSuccess'
                            ),
                            message: this.paylinkMessage,
                        });
                    } else {
                        this.createNotificationError({
                            title: this.$tc(
                                'buckaroo-payment.settingsForm.titleError'
                            ),
                            message: this.translateResponseMessage(
                                response.message
                            ),
                        });
                    }
                    this.isPaylinkAvailable = true;
                })
                .catch((errorResponse) => {
                    this.createNotificationError({
                        title: this.$tc(
                            'buckaroo-payment.settingsForm.titleError'
                        ),
                        message: this.getErrorResponseMessage(errorResponse),
                    });
                    this.isPaylinkAvailable = true;
                });
        },

        getConfigValue(field) {
            return this.config[`BuckarooPayments.config.${field}`];
        },

        /** Translates an admin snippet key; any other message is shown as it is. */
        translateResponseMessage(message, params = {}) {
            if (typeof message !== 'string' || message.trim() === '') {
                return this.$t('buckaroo-payment.general_request_error');
            }
            if (message.startsWith('buckaroo-payment.')) {
                return this.$t(message, params);
            }
            return message;
        },

        getErrorResponseMessage(errorResponse) {
            return this.translateResponseMessage(
                errorResponse?.response?.data?.message
            );
        },

        captureOrder(transaction) {
            this.isCapturePossible = false;
            this.isLoading = true;
            this.BuckarooPaymentService.captureOrder(
                transaction,
                this.transactionsToRefund,
                this.orderItems
            )
                .then((response) => {
                    if (response && response.status) {
                        this.createNotificationSuccess({
                            title: this.$tc(
                                'buckaroo-payment.settingsForm.titleSuccess'
                            ),
                            message: this.translateResponseMessage(
                                response.message
                            ),
                        });
                    } else {
                        this.createNotificationError({
                            title: this.$tc(
                                'buckaroo-payment.settingsForm.titleError'
                            ),
                            message: this.translateResponseMessage(
                                response && response.message
                            ),
                        });
                    }
                    this.isLoading = false;
                    this.isCapturePossible = true;
                    this.createdComponent();
                })
                .catch((errorResponse) => {
                    this.createNotificationError({
                        title: this.$tc(
                            'buckaroo-payment.settingsForm.titleError'
                        ),
                        message: this.getErrorResponseMessage(errorResponse),
                    });
                    this.isLoading = false;
                    this.isCapturePossible = true;
                });
        },

        klarnaMor(action) {
            this.isLoading = true;
            this.BuckarooPaymentService.klarnaMor(this.orderId, action)
                .then((response) => {
                    if (response.status) {
                        this.createNotificationSuccess({
                            title: this.$tc(
                                'buckaroo-payment.settingsForm.titleSuccess'
                            ),
                            message: this.translateResponseMessage(
                                response.message
                            ),
                        });
                    } else {
                        this.createNotificationError({
                            title: this.$tc(
                                'buckaroo-payment.settingsForm.titleError'
                            ),
                            message: this.translateResponseMessage(
                                response.message
                            ),
                        });
                    }
                    this.isLoading = false;
                    this.createdComponent();
                })
                .catch((errorResponse) => {
                    this.createNotificationError({
                        title: this.$tc(
                            'buckaroo-payment.settingsForm.titleError'
                        ),
                        message: this.getErrorResponseMessage(errorResponse),
                    });
                    this.isLoading = false;
                });
        },
    },
});
