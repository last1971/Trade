<template>
    <span>
        <v-btn small outlined :loading="busy" :disabled="!ids.length && !codes.length" @click="settings = true">
            <v-icon small left>mdi-printer</v-icon>
            <slot>Печать этикетки</slot>
        </v-btn>
        <v-dialog v-model="settings" max-width="460">
            <v-card>
                <v-card-title>Печать этикеток</v-card-title>
                <v-card-text>
                    <div class="mb-3">Размер этикетки: 35 × 61 мм</div>
                    <v-radio-group v-model="template" hide-details class="mt-0">
                        <v-radio label="Только код" value="35x61"/>
                        <v-radio label="Код и наименование" value="35x61-name"/>
                        <v-radio label="Код и количество" value="35x61-quantity"/>
                        <v-radio label="Код, наименование и количество" value="35x61-name-quantity"/>
                    </v-radio-group>
                </v-card-text>
                <v-card-actions>
                    <v-spacer/>
                    <v-btn text @click="settings = false">Отмена</v-btn>
                    <v-btn color="primary" :loading="busy" @click="print">Скачать PDF</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <!-- Отказы списком: печать бывает частичной, и по каждому коду
             причина своя — чей он в ЧЗ, нет хвоста, ЧЗ его не знает. -->
        <v-dialog v-model="dialog" max-width="760">
            <v-card>
                <v-card-title class="subtitle-1">
                    {{ count ? 'Напечатано ' + count + ', не напечатано ' + failed.length : 'Ничего не напечатано' }}
                </v-card-title>
                <v-simple-table dense>
                    <tbody>
                    <tr v-for="f in failed" :key="f.ki + f.reason">
                        <td class="mono">{{ f.ki === '*' ? '' : f.ki }}</td>
                        <td>{{ f.reason }}</td>
                    </tr>
                    </tbody>
                </v-simple-table>
                <v-card-actions>
                    <v-spacer/>
                    <v-btn text @click="dialog = false">Закрыть</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </span>
</template>

<script>
import FileSaver from "file-saver";

/**
 * Печать этикеток ЧЗ — одна кнопка на список, карточку и скан.
 * ids — наши коды (MARKCODE), codes — отсканированные КМ, которых в базе нет.
 * Что печатать, решает сервер: код должен числиться за нами в Честном знаке.
 */
export default {
    name: "MarkLabelsButton",
    props: {
        ids: {type: Array, default: () => []},
        codes: {type: Array, default: () => []},
    },
    data() {
        return {
            busy: false,
            settings: false,
            template: '35x61-name-quantity',
            dialog: false,
            count: 0,
            failed: [],
        };
    },
    methods: {
        print() {
            this.busy = true;
            axios.post('/api/mark-code-labels', {ids: this.ids, codes: this.codes, template: this.template})
                .then(({data}) => {
                    this.settings = false;
                    this.count = data.pdf ? data.count : 0;
                    this.failed = data.failed || [];
                    if (data.pdf) {
                        FileSaver.saveAs(this.pdfBlob(data.pdf), data.fileName || 'labels.pdf');
                    }
                    if (this.failed.length) {
                        this.dialog = true;
                    }
                })
                .catch((e) => this.$store.commit('SNACKBAR/ERROR',
                    (e.response && e.response.data && e.response.data.message) || 'Не удалось напечатать', {root: true}))
                .then(() => this.busy = false);
        },
        pdfBlob(base64) {
            const bin = atob(base64);
            const bytes = new Uint8Array(bin.length);
            for (let i = 0; i < bin.length; i++) {
                bytes[i] = bin.charCodeAt(i);
            }
            return new Blob([bytes], {type: 'application/pdf'});
        },
    },
};
</script>

<style scoped>
.mono {
    font-family: monospace;
    font-size: 12px;
    word-break: break-all;
}
</style>
