import Vue from 'vue'
import seller from "./seller";

const state = {
    data: [],
    headers: [
        {text: 'Поставщик', value: 'seller', sortable: false},
        {text: 'Название', value: 'name', sortable: false},
        {text: 'Количество', value: 'quantity', sortable: false},
        {text: 'Цена', value: 'price', sortable: false},
        {text: 'Cумма', value: 'amount', sortable: false},
        {text: 'Срок', value: 'deliveryTime', sortable: false},
    ],
    name: 'seller-price',
    quantity: 1,
    isAll: false,
    sellers: JSON.parse(localStorage.getItem('isApiSeller') || '[]').map(seller => ({
        ...seller,
        loading: false,
    })),
    sources: new Map(),
    selectedSellerId: null,
};

const getters = {
    URL: state => `/api/${state.name}`,
    IS_INPUT: (state, getters, rootState, rootGetters) => {
        return rootGetters['AUTH/HAS_PERMISSION']('seller-price.full');
    },
    QUANTITY: state => state.quantity,
    IS_ALL: state => state.isAll,
    HEADERS: state => state.headers,
    SORTED_DATA: (state, getters, rootState, rootGetters) => {
        return _.sortBy(
            state.data,
            (line) => line.orderQuantity * rootGetters['EXCHANGE-RATE/TO_RUB'](line.CharCode, line.price, line.sellerId)
        );
    },
    FILTERD_DATA: (state, getters) => {
        return _.filter(getters.SORTED_DATA, (price) => {
            return (
                    (
                        price.orderQuantity >= state.quantity
                        &&
                        price.orderQuantity <= price.quantity
                        &&
                        price.minQuantity <= price.maxQuantity
                    )
                    ||
                    state.isAll
                )
                &&
                (state.selectedSellerId === null || state.selectedSellerId === price.sellerId)
                &&
                price.isInput === getters.IS_INPUT;
        })
    },
    RETAIL_PRICE: (state) => (line) => {
        const ret =  _.find(state.data, (price) => {
            //if (price.minQuantity <= state.quantity) debugger;
            return    !price.isInput
                &&
                price.minQuantity <= line.orderQuantity //state.quantity
                &&
                price.maxQuantity >= line.orderQuantity //state.quantity
                &&
                price.code === line.code
                &&
                price.sellerId === line.sellerId
                &&
                price.warehouseCode === line.warehouseCode
            }
        );
        return ret ? ret.price : 0;
    },
    SELLERS: state => _.sortBy(state.sellers, 'name'),
    SELLER_LINES_QUANTITY: state => sellerId => {
        return _.uniqBy(_.filter(state.data, {sellerId}), 'code').length;
    },
    SELECTED_SELLER_ID: state => state.selectedSellerId,
}

const mutations = {
    ADD_DATA(state, data) {
        state.data = data.concat(state.data);
    },
    CLEAR_DATA(state) {
        for (let source of state.sources.values()) {
            source.cancel('Cancel request');
        }
        state.sources.clear();
        state.data = [];
    },
    CLEAR_SELLER_DATA(state, sellerId) {
        state.data = _.filter(state.data, (line) => line.sellerId !== sellerId);
    },
    SET_QUANTITY(state, quantity) {
        state.quantity = quantity;
        state.data = state.data.map((line) => {
            const minQuantity = quantity > line.minQuantity ? quantity : line.minQuantity;
            const modulo = minQuantity % line.multiplicity
            const multQuantity = modulo === 0 ? minQuantity : minQuantity - modulo + line.multiplicity;
            line.orderQuantity = multQuantity > line.maxQuantity ? line.maxQuantity : multQuantity;
            return line;
        });
    },
    SET_IS_ALL(state, isAll) {
        state.isAll = !!isAll;
    },
    SET_SELLERS(state, sellers) {
        const currentById = _.keyBy(state.sellers, 'sellerId');
        state.sellers = sellers.map(seller => {
            const current = currentById[seller.sellerId];
            if (!current) return { ...seller, loading: false };

            // Оставляем выбор пользователя и тот же объект для запросов в работе.
            Vue.set(current, 'name', seller.name);
            Vue.set(current, 'rate', seller.rate);
            Vue.set(current, 'searchType', seller.searchType || null);
            return current;
        });
    },
    SAVE_SELLERS(state) {
        // В localStorage — только выбор пользователя; статус блокировки/загрузки живёт в сессии.
        const sellers = state.sellers.map((seller) => _.omit(seller, ['blockedUntil', 'lastError', 'loading']));
        localStorage.setItem('isApiSeller', JSON.stringify(sellers));
    },
    SELLER_SELECT(state, sellerId) {
        state.selectedSellerId = state.selectedSellerId === sellerId ? null : sellerId;
    },
    // Ответ /blocked — полный список текущих блокировок: кого в нём нет, тот разблокирован.
    SET_BLOCKED(state, blockedById) {
        state.sellers.forEach((seller) => {
            const blocked = blockedById[seller.sellerId] || null;
            // Vue.set — поля могли отсутствовать при создании объекта (API/localStorage),
            // прямое присваивание было бы нереактивным (Vue 2 reactivity caveat).
            Vue.set(seller, 'blockedUntil', blocked ? blocked.blockedUntil : null);
            Vue.set(seller, 'lastError', blocked ? blocked.lastError : null);
        });
    },
    PUSH_SOURCE(state, payload) {
        state.sources.set(payload.id, payload.source);
    },
    PULL_SOURCE(state, id) {
        state.sources.delete(id);
    },
}

const actions = {
    async GET({state, getters, commit, dispatch}, params) {
        try {
            const id = _.uniqueId();
            const CancelToken = axios.CancelToken;
            const source = CancelToken.source();
            commit('PUSH_SOURCE', { id, source });
            const response = await axios.get(getters.URL, { params, cancelToken: source.token });
            const data = response.data.data.map((line) => {
                line.isCache = response.data.cache;
                line.maxQuantity = line.maxQuantity || line.quantity;
//                line.maxQuantity = line.quantity > line.maxQuantity ? line.quantity : line.maxQuantity;
                line.orderQuantity = 1000000;
                return line;
            });
            commit('ADD_DATA', data);
            commit('SET_QUANTITY', state.quantity);
            dispatch('GET_BLOCKED');
            commit('PULL_SOURCE', id);
        } catch (e) {
            if (!axios.isCancel(e) && e.response) {
                commit('SNACKBAR/ERROR', e.response.data.message, {root: true});
            }
        }
    },
    async GET_SELLERS({state, commit, getters}) {
        try {
            const response = await axios.get(getters.URL + '/sellers');
            commit('SET_SELLERS', response.data);
        } catch (e) {
            commit('SNACKBAR/ERROR', e.response.data.message, {root: true});
        }
    },
    async GET_BLOCKED({commit, getters}) {
        try {
            const response = await axios.get(getters.URL + '/blocked');
            const blockedById = {};
            response.data.forEach((item) => {
                // blockedUntil может быть 'unknown' (старый формат кэша) или уже в прошлом
                if (item.blockedUntil && new Date(item.blockedUntil) > new Date()) {
                    blockedById[parseInt(item.id)] = {
                        blockedUntil: item.blockedUntil,
                        lastError: item.lastError || null,
                    };
                }
            });
            commit('SET_BLOCKED', blockedById);
        } catch (e) {
            // не критично, просто не покажем статус блокировки
        }
    },
    async SAVE_SELLER_PRICE({state, getters}, item) {
        axios.put('/api/seller-good/' + item.sellerGoodId, _.pick(item, ['goodId']));
    }
}

export default {
    namespaced: true,
    state,
    getters,
    mutations,
    actions
}
