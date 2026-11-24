<template>
    <v-card v-if="visible" outlined class="mt-4">
        <v-card-title class="subtitle-1">Деление марки</v-card-title>
        <v-card-text>
            <v-progress-linear v-if="initialLoading" indeterminate class="mb-3"/>
            <v-alert v-if="error" type="error" dense outlined>{{ error }}</v-alert>
            <template v-if="operation">
                <div class="mb-4 text-body-1">
                    Было {{ operation.original_quantity }} шт. · Отделяем {{ separated }} шт. ·
                    {{ operation.stage === 'done' ? 'Осталось' : 'Останется' }} {{ operation.remaining }} шт.
                </div>
                <ol class="division-steps">
                    <li v-for="(step, index) in steps" :key="step.key" class="mb-3 d-flex align-start">
                        <v-icon v-if="index < stepIndex || operation.stage === 'done'" color="success" class="mr-3">mdi-check-circle</v-icon>
                        <v-icon v-else-if="index === stepIndex && operation.paused" color="error" class="mr-3">mdi-alert-circle</v-icon>
                        <v-progress-circular v-else-if="index === stepIndex" indeterminate size="24" width="2" class="mr-3"/>
                        <v-icon v-else class="mr-3">mdi-circle-outline</v-icon>
                        <div>
                            <div :class="{'font-weight-medium': index === stepIndex}">{{ step.text }}</div>
                            <div v-if="index === 0 && operation.children" class="text-caption">Выпущено: {{ operation.children.length }}</div>
                            <div v-if="index === 2 && operation.batch_id" class="text-caption">Пачка №{{ operation.batch_id }}</div>
                        </div>
                    </li>
                </ol>
                <v-alert v-if="operation.paused" type="warning" outlined dense>
                    {{ operation.error }}
                    <div class="mt-2">
                        <v-btn small outlined :loading="busy" :disabled="!canEdit" @click="resume">Проверить и продолжить</v-btn>
                        <router-link v-if="operation.batch_id" class="ml-3" :to="{name: 'chz-outbox'}">Отправки в ЧЗ</router-link>
                    </div>
                </v-alert>
                <v-alert v-else-if="registered && operation.stage !== 'done'" type="info" outlined dense>
                    В нашей базе осталось {{ operation.remaining }} шт. Ожидаем подтверждения ЧЗ.
                </v-alert>
                <v-btn v-if="operation.issued_labels_ready && operation.stage !== 'done'" small outlined
                       :loading="printing" @click="printIssued">
                    <v-icon small left>mdi-printer</v-icon>Печать новых марок · только код
                </v-btn>
                <template v-if="registered">
                    <v-simple-table dense class="mb-3">
                        <thead><tr><th>Новая марка</th><th class="text-right">Количество</th></tr></thead>
                        <tbody><tr v-for="child in operation.children" :key="child.ki">
                            <td><router-link class="division-ki" :to="{name: 'mark-code', params: {id: child.id}}">{{ child.ki }}</router-link></td>
                            <td class="text-right">{{ child.quantity }} шт.</td>
                        </tr></tbody>
                    </v-simple-table>
                    <mark-labels-button v-if="operation.stage === 'done'" :ids="childIds">Скачать этикетки</mark-labels-button>
                    <v-btn v-if="operation.stage === 'done' && canEdit && code.QUANTITY > 1" text class="ml-2" @click="newDivision">Разделить ещё</v-btn>
                </template>
            </template>
            <template v-else-if="!initialLoading && !error">
                <div class="mb-3 text-body-1">На исходной марке: <b>{{ code.QUANTITY }} шт.</b></div>
                <v-alert v-if="unavailable" type="info" dense outlined>{{ unavailable }}</v-alert>
                <div v-for="(row, index) in rows" :key="row.key" class="d-flex align-start division-row">
                    <v-text-field v-model="row.value" :label="'Новая марка ' + (index + 1)" suffix="шт."
                                  outlined dense inputmode="numeric" :disabled="busy || !!unavailable"
                                  :error-messages="row.value === '' && !touched ? [] : form.errors[index]"
                                  @input="touched = true; requestId = null"/>
                    <v-btn icon class="ml-2" :disabled="busy || rows.length === 1" title="Удалить строку" @click="remove(index)">
                        <v-icon>mdi-close</v-icon>
                    </v-btn>
                </div>
                <v-btn text small :disabled="busy || !!unavailable || rows.length >= 500" @click="add">Добавить марку</v-btn>
                <div class="mt-4 mb-2">Новых марок: {{ rows.length }} · Отделяем: {{ form.total }} шт. ·
                    Останется: {{ form.remaining }} шт.</div>
                <div v-if="form.error" class="error--text mb-2">{{ form.error }}</div>
                <v-btn color="primary" :disabled="!form.valid || !!unavailable || busy" @click="confirmation = true">
                    Разделить
                </v-btn>
            </template>
            <v-btn v-if="error" text small :loading="busy" @click="load">Обновить состояние</v-btn>
        </v-card-text>
        <v-dialog v-model="confirmation" max-width="570" :persistent="busy">
            <v-card>
                <v-card-title>Вы таки уверены?</v-card-title>
                <v-card-text>
                    Будет выпущено {{ rows.length }} новых марок на {{ form.total }} шт.
                    На исходной останется {{ form.remaining }} шт.
                    <div class="mt-2">Выпуск марок оплачивается в ЧЗ.</div>
                </v-card-text>
                <v-card-actions class="division-confirm pa-4">
                    <v-btn color="primary" :loading="busy" :disabled="!form.valid" @click="start">Таки да, уверен</v-btn>
                    <v-btn text :disabled="busy" class="mt-2 ml-0" @click="confirmation = false">
                        Я таки уверен, но вы меня уже заставляете сомневаться
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </v-card>
</template>

<script>
import FileSaver from 'file-saver';
import MarkLabelsButton from './MarkLabelsButton';
import {divisionForm, divisionRequestId} from '../../helpers/markDivision';

export default {
    name: 'MarkCodeDivision',
    components: {MarkLabelsButton},
    props: {code: {type: Object, required: true}, chz: {type: Object, default: null}},
    data() {
        return {rows: [{key: 1, value: ''}], nextKey: 2, touched: false, confirmation: false,
            busy: false, printing: false, initialLoading: true, operation: null, error: '', requestId: null,
            timer: null, active: true, lastProgress: null,
            steps: [
                {key: 'emitting', text: 'Выпуск новых марок'},
                {key: 'registering', text: 'Сохранение в нашей базе'},
                {key: 'reporting', text: 'Отправка отчёта о делении'},
                {key: 'confirming', text: 'Подтверждение результата и количества'},
                {key: 'done', text: 'Деление завершено'},
            ]};
    },
    computed: {
        canEdit() { return this.$store.getters['AUTH/HAS_PERMISSION']('good.update'); },
        visible() { return !!this.operation || (this.canEdit && this.code.QUANTITY > 1); },
        form() { return divisionForm(this.rows.map(row => row.value), this.code.QUANTITY); },
        separated() { return this.operation.quantities.reduce((a, b) => a + b, 0); },
        childIds() { return (this.operation.children || []).map(child => child.id); },
        stepIndex() { return this.steps.findIndex(step => step.key === this.operation.stage); },
        registered() { return this.operation && ['reporting', 'confirming', 'done'].includes(this.operation.stage); },
        unavailable() {
            if (!this.canEdit) return 'Нет права на деление';
            if (!this.chz) return 'Ожидаем сведения ЧЗ';
            if (!this.chz.ours || this.chz.status !== 'INTRODUCED' || Number(this.code.STATUS) !== 5 || Number(this.code.TRANSFER_TYPE || 0) !== 0)
                return 'Делить можно свободную марку нашей организации в обороте';
            if (this.chz.quantity == null || this.chz.quantity !== this.code.QUANTITY)
                return 'Количество в нашей базе и ЧЗ не совпадает или не подтверждено';
            if (['REALPRICECODE', 'REALPRICEFCODE', 'SHOPLOGCODE', 'SPISID', 'SPISSKLADCODE', 'SPISSHOPCODE'].some(key => this.code[key]))
                return 'Марка привязана к документу';
            return '';
        },
    },
    mounted() { this.load(); },
    activated() { this.active = true; this.load(); },
    deactivated() { this.active = false; clearTimeout(this.timer); },
    beforeDestroy() { this.active = false; clearTimeout(this.timer); },
    methods: {
        add() { this.rows.push({key: this.nextKey++, value: ''}); this.requestId = null; },
        remove(index) { this.rows.splice(index, 1); this.requestId = null; },
        schedule() {
            clearTimeout(this.timer);
            if (this.active && (!this.operation || this.operation.stage !== 'done')) this.timer = setTimeout(this.load, 5000);
        },
        accept(operation) {
            this.operation = operation;
            const progress = operation && operation.stage;
            if (operation && progress !== this.lastProgress && ['reporting', 'confirming', 'done'].includes(progress)) this.$emit('changed');
            this.lastProgress = progress;
        },
        async load() {
            if (!this.active || this.busy) return;
            this.busy = true;
            try {
                const {data} = await axios.get('/api/mark-code/' + this.code.MARKCODE + '/division');
                if (!this.active) return;
                this.accept(data.operation);
                this.error = '';
            } catch (e) { this.error = this.message(e); }
            finally { this.busy = false; this.initialLoading = false; this.schedule(); }
        },
        async start() {
            if (this.busy || !this.form.valid || this.unavailable) return;
            clearTimeout(this.timer);
            this.busy = true;
            this.error = '';
            try {
                this.requestId = this.requestId || divisionRequestId();
                const {data} = await axios.post('/api/mark-code/' + this.code.MARKCODE + '/division',
                    {requestId: this.requestId, quantities: this.rows.map(row => Number(row.value))});
                if (this.active) this.accept(data.operation);
            } catch (e) { this.error = this.message(e); }
            finally { this.busy = false; this.confirmation = false; this.schedule(); }
        },
        async printIssued() {
            if (this.printing) return;
            this.printing = true;
            const id = this.operation.id;
            try {
                const {data} = await axios.get('/api/mark-code/' + this.code.MARKCODE + '/division/' + id + '/labels',
                    {responseType: 'blob'});
                FileSaver.saveAs(data, 'division_' + id + '.pdf');
            } catch (e) {
                this.$store.commit('SNACKBAR/ERROR', 'Не удалось скачать этикетки выпущенных марок. Попробуйте ещё раз.');
            } finally {
                this.printing = false;
            }
        },
        async resume() {
            if (this.busy) return;
            this.busy = true;
            try {
                const {data} = await axios.post('/api/mark-code/' + this.code.MARKCODE + '/division/' + this.operation.id + '/resume');
                if (this.active) this.accept(data.operation);
                this.error = '';
            } catch (e) { this.error = this.message(e); }
            finally { this.busy = false; this.schedule(); }
        },
        newDivision() {
            clearTimeout(this.timer);
            this.operation = null;
            this.rows = [{key: this.nextKey++, value: ''}];
            this.requestId = null;
            this.touched = false;
        },
        message(e) { return (e.response && e.response.data && e.response.data.message) || 'Не удалось получить состояние деления'; },
    },
};
</script>

<style scoped>
.division-row { max-width: 420px; }
.division-steps { list-style: none; padding: 0; }
.division-ki { font-family: monospace; overflow-wrap: anywhere; }
.division-confirm { flex-direction: column; align-items: stretch; }
.division-confirm .v-btn { height: auto; min-height: 36px; padding: 10px 12px; }
.division-confirm ::v-deep .v-btn__content { white-space: normal; line-height: 1.4; }
</style>
