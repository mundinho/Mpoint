<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import LoadingSpinner from './LoadingSpinner.vue'
import { useI18n } from 'vue-i18n'


import {
  restartCampaign as restartCampaignApi,
  getCampaign,
  updateCampaign,
  activateCampaign as activateCampaignApi,
  pauseCampaign as pauseCampaignApi,
  closeCampaignApi,
  getPrizeSummary,
  getPrizeBank,
  createPrizeBankItem,
  deletePrizeBankItem,
  updatePrizeBankItem,
  getCampaignPrizes,
createCampaignPrize,
updateCampaignPrize,
deleteCampaignPrize,
} from '../services/api'
import { campaignHostSuffix, campaignLink, isValidCampaignSlug } from '../site'
import { isValidMozPhone, normalizeMozPhone } from '../utils/telefone'

// 258841234567 → 84 123 4567 (como se escreve no formulário)
function formatNoticePhone(value) {
  const local = String(value || '').replace(/^258/, '')
  return local.replace(/^(\d{2})(\d{3})(\d{4})$/, '$1 $2 $3')
}

const { t } = useI18n()

const props = defineProps({
  campaignId: {
    type: [Number, String],
    default: null
  }
})

const emit = defineEmits([
  'switch-campaign',
  'campaign-reset',
  'logout',
  'toast',
   'confirm'
])

function translatePrizeStatus(status) {
  if (status === 'Disponível') {
    return t('campaignManagement.prizes.manualTable.available')
  }

  if (status === 'Atribuído') {
    return t('campaignManagement.prizes.manualTable.assigned')
  }

  if (status === 'Entregue') {
    return t('campaignManagement.prizes.manualTable.delivered')
  }

  return status
}

function showToast(message, type = 'error') {
  emit('toast', {
    message,
    type
  })
}

function requestConfirm(message, action) {
  emit('confirm', {
    message,
    action
  })
}

const campaign = ref({
  id: null,
  name: '',
  status: '',
  startDate: '',
  endDate: '',
  totalNumbers: 1000,
  totalPrizes: 10,
  otpValidity: 5,
  smsResultEnabled: true,
resultSmsText: '',
  winnerNoticePhone: ''
})

const originalCampaign = ref(null)

function snapshotCampaign() {
  originalCampaign.value = { ...campaign.value }
}

const isLoadingCampaign = ref(false)
const isSavingCampaign = ref(false)

const isActivatingCampaign = ref(false)
const isPausingCampaign = ref(false)
const isLoadingPrizeSummary = ref(false)

const prizes = ref([])

const prizeSummary = ref([])
const prizeSummarySearch = ref('')

const filteredPrizeSummary = computed(() => {
  const value = prizeSummarySearch.value
    .trim()
    .toLowerCase()

  if (!value) {
    return prizeSummary.value
  }

  return prizeSummary.value.filter(prize =>
    String(prize.nome || '')
      .toLowerCase()
      .includes(value)
  )
})

const totalPrizeQuantity = computed(() =>
  prizeSummary.value.reduce(
    (total, prize) =>
      total + Number(prize.quantidade_total || 0),
    0
  )
)

const totalAssignedQuantity = computed(() =>
  prizeSummary.value.reduce(
    (total, prize) =>
      total + Number(prize.quantidade_atribuida || 0),
    0
  )
)

const totalRemainingQuantity = computed(() =>
  prizeSummary.value.reduce(
    (total, prize) =>
      total + Number(prize.quantidade_remanescente || 0),
    0
  )
)

async function loadPrizeSummary() {
  const token = localStorage.getItem('adminToken')

  isLoadingPrizeSummary.value = true

  try {
    const response = await getPrizeSummary(props.campaignId, token)

    prizeSummary.value = Array.isArray(response)
      ? response
      : response.data || response.premios || []
  } catch (error) {
    console.error(
      'Erro ao carregar resumo dos prémios:',
      error
    )

    showToast(error.message, 'error')
  } finally {
    isLoadingPrizeSummary.value = false
  }
}





const campaignStatusLabel = computed(() => {
  const labels = {
    ativa: t('campaignManagement.status.active'),
    pausada: t('campaignManagement.status.paused'),
    encerrada: t('campaignManagement.status.closed')
  }

  return labels[campaign.value.status] || campaign.value.status
})

// Aplica a resposta genuína do servidor (nunca um "patch" local com valores
// adivinhados) — usado sempre que carregamos ou recarregamos a campanha.
function applyCampaignResponse(campaignResponse) {
  campaign.value = {
    id: campaignResponse.id,
    name: campaignResponse.nome || '',
    slug: campaignResponse.slug || '',
    status: campaignResponse.estado || '',
    startDate: campaignResponse.data_inicio
      ? campaignResponse.data_inicio.substring(0, 10)
      : '',
    endDate: campaignResponse.data_fim
      ? campaignResponse.data_fim.substring(0, 10)
      : '',
    totalNumbers: campaignResponse.total_quadrados || 1000,
    totalPrizes: campaignResponse.total_premios || 10,
    otpValidity: campaignResponse.otp_validade_minutos || 5,
    smsResultEnabled:campaignResponse.sms_resultado_ativo ?? true,
    resultSmsText: campaignResponse.texto_sms_resultado || '',
    winnerNoticePhone: formatNoticePhone(campaignResponse.telefone_notificacao_vencedor)
  }

  snapshotCampaign()

 

 

  if (
    campaignResponse.modo_distribuicao === 'manual' &&
    Array.isArray(campaignResponse.premios)
  ) {
    prizes.value = campaignResponse.premios.map((prize, index) => ({
      id: prize.id || `manual-${index}`,
      winningNumber: prize.numero,
      name: prize.nome || '',
      scheduledDay: prize.data_programada
        ? prize.data_programada.substring(0, 10)
        : '',
      status: prize.entregue ? 'Entregue' : 'Disponível'
    }))
  }
}


// ===============================
// CAMPANHA
// ===============================

async function saveCampaign() {
  if (isSavingCampaign.value) return

  const token = localStorage.getItem('adminToken')

  if (!campaign.value.id) {
  showToast(
  t('campaignManagement.messages.campaignNotIdentified'),
  'warning'
)
    return
  }

  const slug = (campaign.value.slug || '').trim().toLowerCase()
  const noticePhone = (campaign.value.winnerNoticePhone || '').trim()

  if (noticePhone && !isValidMozPhone(noticePhone)) {
    showToast(t('campaignManagement.information.winnerNoticeInvalid'), 'warning')
    return
  }

  if (slug && !isValidCampaignSlug(slug)) {
    showToast(t('campaignManagement.link.invalid'), 'warning')
    return
  }

  isSavingCampaign.value = true

  try {
    await updateCampaign(
      campaign.value.id,
      {
  nome: campaign.value.name,
  ...(slug ? { slug } : {}),
  data_inicio: campaign.value.startDate,
  data_fim: campaign.value.endDate,
  total_quadrados: campaign.value.totalNumbers,
  total_premios: campaign.value.totalPrizes,
  otp_validade_minutos: campaign.value.otpValidity,

  sms_resultado_ativo:
    campaign.value.smsResultEnabled,

  texto_sms_resultado:
    campaign.value.resultSmsText.trim() || null,

  telefone_notificacao_vencedor:
    noticePhone ? normalizeMozPhone(noticePhone) : null
},
      token
    )

    snapshotCampaign()

   showToast(
  t('campaignManagement.messages.campaignUpdated'),
  'success'
)
  } catch (error) {
    showToast(error.message, 'error')
  } finally {
    isSavingCampaign.value = false
  }
}

function cancelChanges() {
  if (originalCampaign.value) {
    campaign.value = { ...originalCampaign.value }
  }

showToast(
  t('campaignManagement.messages.changesCancelled'),
  'info'
)
}



// ===============================
// BANCO DE PRÉMIOS
// ===============================

const prizeBank = ref([])
const campaignPrizes = ref([])
const showCampaignPrizeForm = ref(false)
const editingCampaignPrizeId = ref(null)

const campaignPrizeForm = ref({
  prizeBankId: '',
  distributionMode: '',
  winningNumber: '',
  quantity: 1,
  randomnessLogic: 'uniforme',
  scheduledDay: ''
})

const selectedBankPrizeQuantity = computed(() => {
  const item = prizeBank.value.find(
    prize => Number(prize.id) === Number(campaignPrizeForm.value.prizeBankId)
  )

  return item?.quantidade_padrao || 1
})

const selectedBankPrizeUsedQuantity = computed(() => {
  return campaignPrizes.value
    .filter(item => {
      const samePrizeBank =
        Number(item.premio_banco_id) ===
        Number(campaignPrizeForm.value.prizeBankId)

      const isCurrentEditingItem =
        editingCampaignPrizeId.value !== null &&
        Number(item.id) === Number(editingCampaignPrizeId.value)

      return samePrizeBank && !isCurrentEditingItem
    })
    .reduce(
      (total, item) =>
        total + Number(item.quantidade || 0),
      0
    )
})

const selectedBankPrizeRemainingQuantity = computed(() => {
  return Math.max(
    selectedBankPrizeQuantity.value -
    selectedBankPrizeUsedQuantity.value,
    0
  )
})



const newBankItemName = ref('')
const newBankItemDescription = ref('')
const newBankItemQuantity = ref(1)
const editingBankItemId = ref(null)
const isSavingBankItem = ref(false)

async function loadPrizeBank() {
  const token = localStorage.getItem('adminToken')

  try {
    const response = await getPrizeBank(token)
    prizeBank.value = Array.isArray(response) ? response : response.data || []
  } catch (error) {
    showToast(error.message, 'error')
  }
}

async function loadCampaignPrizes() {
  const token = localStorage.getItem('adminToken')

  try {
    const response = await getCampaignPrizes(
      props.campaignId,
      token
    )

    campaignPrizes.value = Array.isArray(response)
      ? response
      : response.data || []
  } catch (error) {
    showToast(error.message, 'error')
  }
}

function openCampaignPrizeForm() {
  
  editingCampaignPrizeId.value = null

  campaignPrizeForm.value = {
    prizeBankId: '',
    distributionMode: '',
    winningNumber: '',
    quantity: 1,
    randomnessLogic: 'uniforme',
    scheduledDay: campaign.value.startDate || ''
  }

  showCampaignPrizeForm.value = true
}

function editCampaignPrize(item) {
  editingCampaignPrizeId.value = item.id

  campaignPrizeForm.value = {
    prizeBankId: item.premio_banco_id || '',
    distributionMode: item.modo_distribuicao || '',
    winningNumber: item.numero || '',
    quantity: item.quantidade || 1,
    randomnessLogic: item.logica_aleatoriedade || 'uniforme',
    scheduledDay: item.data_programada
      ? item.data_programada.substring(0, 10)
      : ''
  }

  showCampaignPrizeForm.value = true
}

function removeCampaignPrize(item) {
  requestConfirm(
    t('campaignManagement.campaignPrizes.confirmRemove'),
    () => executeRemoveCampaignPrize(item)
  )
}

async function executeRemoveCampaignPrize(item) {
  const token = localStorage.getItem('adminToken')

  try {
    await deleteCampaignPrize(
      props.campaignId,
      item.id,
      token
    )

    await loadCampaignPrizes()
    await loadPrizeSummary()

    showToast(
      t('campaignManagement.messages.campaignPrizeRemoved'),
      'success'
    )
  } catch (error) {
    showToast(error.message, 'error')
  }
}

function closeCampaignPrizeForm() {
  showCampaignPrizeForm.value = false
  editingCampaignPrizeId.value = null
}

async function saveBankItem() {
  const name = newBankItemName.value.trim()

  if (!name) {
 showToast(
  t('campaignManagement.messages.enterPrizeName'),
  'warning'
)
    return
  }

  const token = localStorage.getItem('adminToken')
  isSavingBankItem.value = true

  try {
  const data = {
    nome: name,
    descricao: newBankItemDescription.value.trim() || null,
    quantidade_padrao: newBankItemQuantity.value || 1
  }

  if (editingBankItemId.value !== null) {
    await updatePrizeBankItem(
      editingBankItemId.value,
      data,
      token
    )
  } else {
    await createPrizeBankItem(
      data,
      token
    )
  }

  newBankItemName.value = ''
  newBankItemDescription.value = ''
  newBankItemQuantity.value = 1
  editingBankItemId.value = null

  await loadPrizeBank()

  showToast(
    t('campaignManagement.messages.prizeAddedToBank'),
    'success'
  )
} catch (error) {
    showToast(error.message, 'error')
  } finally {
    isSavingBankItem.value = false
  }
}

function removeBankItem(item) {
  requestConfirm(
    t('campaignManagement.prizes.confirmRemoveFromBank'),
    () => executeRemoveBankItem(item)
  )
}

async function executeRemoveBankItem(item) {
  const token = localStorage.getItem('adminToken')

  try {
    await deletePrizeBankItem(item.id, token)
    await loadPrizeBank()
  } catch (error) {
    showToast(error.message, 'error')
  }
}


function editBankItem(item) {
  editingBankItemId.value = item.id
  newBankItemName.value = item.nome || ''
  newBankItemDescription.value = item.descricao || ''
  newBankItemQuantity.value = item.quantidade_padrao || 1
}














// Imagem de partilha (gerada pelo servidor para cada campanha)
const sharePreviewStamp = ref(Date.now())
const sharePreviewFailed = ref(false)

const sharePreviewUrl = computed(() => {
  const link = campaignLink(originalCampaign.value?.slug)
  return link ? `${link}/og-imagem.png?t=${sharePreviewStamp.value}` : ''
})

watch(
  () => [originalCampaign.value?.slug, originalCampaign.value?.name],
  () => {
    sharePreviewFailed.value = false
    sharePreviewStamp.value = Date.now()
  }
)

async function copyCampaignLink() {
  const link = campaignLink(originalCampaign.value?.slug)
  if (!link) return

  try {
    await navigator.clipboard.writeText(link)
    showToast(t('campaignManagement.link.copied'), 'success')
  } catch {
    showToast(link, 'info')
  }
}

// ===============================
// ACTIVAR CAMPANHA
// ===============================

function activateCampaign() {
  if (!originalCampaign.value?.slug) {
    showToast(t('campaignManagement.link.requiredToActivate'), 'warning')
    return
  }

  requestConfirm(
    t('campaignManagement.messages.activateConfirmMulti', {
      link: campaignLink(originalCampaign.value.slug) || originalCampaign.value.slug
    }),
    executeActivateCampaign
  )
}

async function executeActivateCampaign() {
  if (isActivatingCampaign.value) return

  const token = localStorage.getItem('adminToken')

  isActivatingCampaign.value = true

  try {
    await activateCampaignApi(
      campaign.value.id,
      token
    )

    applyCampaignResponse(await getCampaign(campaign.value.id, token))

    showToast('A campanha foi activada.', 'success')
  } catch (error) {
    showToast(error.message, 'error')
  } finally {
    isActivatingCampaign.value = false
  }
}


// ===============================
// PAUSAR CAMPANHA
// ===============================

async function pauseCampaign() {
  if (isPausingCampaign.value) return

  const token = localStorage.getItem('adminToken')

  isPausingCampaign.value = true

  try {
    await pauseCampaignApi(
      campaign.value.id,
      token
    )

    applyCampaignResponse(await getCampaign(campaign.value.id, token))

    showToast('A campanha foi pausada.', 'info')
  } catch (error) {
    showToast(error.message, 'error')
  } finally {
    isPausingCampaign.value = false
  }
}


// ===============================
// ENCERRAR CAMPANHA
// ===============================

function closeCampaign() {
  requestConfirm(
    'Tem a certeza de que pretende encerrar a campanha?',
    executeCloseCampaign
  )
}

async function executeCloseCampaign() {
  const token = localStorage.getItem('adminToken')

  try {
    await closeCampaignApi(
      campaign.value.id,
      token
    )

    applyCampaignResponse(await getCampaign(campaign.value.id, token))

    showToast(
      'A campanha foi encerrada.',
      'info'
    )

  } catch (error) {
    showToast(error.message, 'error')
  }
}


// ===============================
// RESET DA CAMPANHA
// ===============================
function resetCampaign() {
  requestConfirm(
    t('campaignManagement.messages.restartConfirm'),
    executeResetCampaign
  )
}

async function executeResetCampaign() {
  const token = localStorage.getItem('adminToken')

  try {
    const resetResponse = await restartCampaignApi(campaign.value.id, token)

    showToast(t('campaignManagement.messages.restarted'), 'success')

    const campaignResponse = await getCampaign(resetResponse.id, token)

    emit('campaign-reset', campaignResponse.id)

    applyCampaignResponse(campaignResponse)
    await loadPrizeSummary()
    await loadPrizeBank()
    await loadCampaignPrizes()

  } catch (error) {
   showToast(error.message, 'error')
  }
}





// ===============================
// AO ABRIR A TELA
// ===============================

onMounted(async () => {
  const token = localStorage.getItem('adminToken')

  if (!token) {
   showToast(
  'Sessão administrativa não encontrada.',
  'warning'
)
    return
  }

  if (!props.campaignId) {
    emit('switch-campaign')
    return
  }

  isLoadingCampaign.value = true

  try {
    // CARREGAR A CAMPANHA SELECCIONADA
    const campaignResponse = await getCampaign(props.campaignId, token)

    applyCampaignResponse(campaignResponse)
    await loadPrizeSummary()
    await loadPrizeBank()
    await loadCampaignPrizes()

  } catch (error) {
    if (error.status === 401) {
      showToast('Sessão expirada, inicie sessão novamente.', 'error')
      localStorage.removeItem('adminToken')
      emit('logout')
      return
    }

    if (error.status === 404) {
      showToast('Esta campanha já não existe. Escolha outra.', 'error')
      emit('switch-campaign')
      return
    }

    showToast(error.message, 'error')
  } finally {
    isLoadingCampaign.value = false
  }
})


async function saveCampaignPrize() {
  if (
    !campaignPrizeForm.value.prizeBankId ||
    !campaignPrizeForm.value.distributionMode
  ) {
    showToast(
      t('campaignManagement.messages.requiredFields'),
      'warning'
    )
    return
  }

  const token = localStorage.getItem('adminToken')

  if (
  campaignPrizeForm.value.distributionMode === 'aleatorio' &&
 Number(campaignPrizeForm.value.quantity) > selectedBankPrizeRemainingQuantity.value
) {
  showToast(
    t('campaignManagement.messages.quantityExceedsBank'),
    'warning'
  )
  return
}

  const data = {
    premio_banco_id: Number(
      campaignPrizeForm.value.prizeBankId
    ),
    modo_distribuicao:
      campaignPrizeForm.value.distributionMode,
    data_programada:
      campaignPrizeForm.value.scheduledDay
        ? `${campaignPrizeForm.value.scheduledDay} 00:00:00`
        : null
  }

  if (
    campaignPrizeForm.value.distributionMode === 'manual'
  ) {
    if (!campaignPrizeForm.value.winningNumber) {
      showToast(
        t('campaignManagement.messages.requiredFields'),
        'warning'
      )
      return
    }

    const winningNumber = Number(
  campaignPrizeForm.value.winningNumber
)

if (
  winningNumber < 1 ||
  winningNumber > campaign.value.totalNumbers
) {
  showToast(
    t('campaignManagement.messages.numberRange', {
      max: campaign.value.totalNumbers
    }),
    'warning'
  )

  return
}

data.numero = winningNumber

   
  }

  if (
    campaignPrizeForm.value.distributionMode === 'aleatorio'
  ) {
    data.quantidade = Number(
      campaignPrizeForm.value.quantity || 1
    )

    data.logica_aleatoriedade =
      campaignPrizeForm.value.randomnessLogic || 'uniforme'
  }

  try {
    if (editingCampaignPrizeId.value !== null) {
      await updateCampaignPrize(
        props.campaignId,
        editingCampaignPrizeId.value,
        data,
        token
      )
    } else {
      await createCampaignPrize(
        props.campaignId,
        data,
        token
      )
    }

    await loadCampaignPrizes()
    await loadPrizeSummary()

    closeCampaignPrizeForm()

    showToast(
      t('campaignManagement.messages.campaignPrizeSaved'),
      'success'
    )
  } catch (error) {
    showToast(error.message, 'error')
  }
}

</script>

<template>
  <div class="management-page">
    <header class="top-header">
      <div class="header-accent"></div>

      <div class="header-content">
        <div class="title-area">
          <div>
           <h1>{{ t('campaignManagement.title') }}</h1>

           <p>
  {{ t('campaignManagement.description') }}
</p>
          </div>
        </div>

        <div class="status-area">
        <span>{{ t('campaignManagement.currentStatus') }}</span>

          <strong
            class="campaign-status"
            :class="{
              active: campaign.status === 'ativa',
              paused: campaign.status === 'pausada',
              closed: campaign.status === 'encerrada'
            }"
          >
            {{ campaignStatusLabel }}
          </strong>
        </div>
      </div>
    </header>

    <main class="management-content">
      <!-- Informações da campanha -->
      <section id="mgmt-info" class="management-card" data-section>
        <div class="section-heading">
          <div>
           <h2>{{ t('campaignManagement.information.title') }}</h2>

<p>
  {{ t('campaignManagement.information.description') }}
</p>
          </div>
        </div>

        <div class="form-grid">
          <div class="field-group field-wide">
            <label for="campaign-name">
  {{ t('campaignManagement.information.name') }}
</label>

           <input
              id="campaign-name"
               v-model="campaign.name"
               type="text"
               autocomplete="off"
/>
          </div>

          <div class="field-group field-wide">
            <label for="campaign-slug">
              {{ t('campaignManagement.link.label') }}
            </label>

            <div class="slug-field">
              <span class="slug-prefix">https://</span>
              <input
                id="campaign-slug"
                v-model="campaign.slug"
                type="text"
                maxlength="63"
                autocomplete="off"
                spellcheck="false"
                placeholder="bci"
                @input="campaign.slug = campaign.slug.toLowerCase().replace(/[^a-z0-9.-]/g, '')"
              />
              <span class="slug-suffix">.{{ campaignHostSuffix }}</span>
            </div>

            <small class="slug-help">
              {{ t('campaignManagement.link.help') }}
            </small>

            <div
              v-if="originalCampaign?.slug"
              class="slug-current"
            >
              <a
                :href="campaignLink(originalCampaign.slug)"
                target="_blank"
                rel="noopener"
              >{{ campaignLink(originalCampaign.slug) }}</a>
              <button
                type="button"
                class="slug-copy"
                @click="copyCampaignLink"
              >
                {{ t('campaignManagement.link.copy') }}
              </button>
            </div>

            <div
              v-if="originalCampaign?.slug"
              class="share-preview"
            >
              <span class="share-title">{{ t('campaignManagement.link.preview') }}</span>
              <img
                v-if="!sharePreviewFailed"
                :key="sharePreviewUrl"
                :src="sharePreviewUrl"
                :alt="t('campaignManagement.link.preview')"
                width="600"
                height="315"
                loading="lazy"
                @error="sharePreviewFailed = true"
              />
              <p
                v-else
                class="share-pending"
              >
                {{ t('campaignManagement.link.previewPending') }}
              </p>
              <small>{{ t('campaignManagement.link.previewHelp') }}</small>
              <a
                v-if="!sharePreviewFailed"
                :href="sharePreviewUrl"
                target="_blank"
                rel="noopener"
                download
              >{{ t('campaignManagement.link.download') }}</a>
            </div>
          </div>

          <div class="field-group">
           <label>
  {{ t('campaignManagement.information.status') }}
</label>

            <div class="status-readonly">
              <strong
                class="campaign-status"
                :class="{
                  active: campaign.status === 'ativa',
                  paused: campaign.status === 'pausada',
                  closed: campaign.status === 'encerrada'
                }"
              >
                {{ campaignStatusLabel }}
              </strong>

             <small>
  {{ t('campaignManagement.information.statusHint') }}
</small>
            </div>
          </div>

          <div class="field-group">
            <label for="start-date">
  {{ t('campaignManagement.information.startDate') }}
</label>

            <input
              id="start-date"
              v-model="campaign.startDate"
              type="date"
            />
          </div>

          <div class="field-group">
            <label for="end-date">
  {{ t('campaignManagement.information.endDate') }}
</label>

            <input
              id="end-date"
              v-model="campaign.endDate"
              type="date"
            />
          </div>

          <div class="field-group">
            <label for="total-numbers">
  {{ t('campaignManagement.information.totalNumbers') }}
</label>

            <input
              id="total-numbers"
              v-model.number="campaign.totalNumbers"
              type="number"
              min="1"
            />
          </div>

          <div class="field-group">
          <label for="total-prizes">
  {{ t('campaignManagement.information.totalPrizes') }}
</label>

            <input
              id="total-prizes"
              v-model.number="campaign.totalPrizes"
              type="number"
              min="1"
            />
          </div>

          <div class="field-group">
          <label for="otp-validity">
  {{ t('campaignManagement.information.otpValidity') }}
</label>

            <input
              id="otp-validity"
              v-model.number="campaign.otpValidity"
              type="number"
              min="1"
            />
          </div>
        </div>

<div class="sms-settings">
  <div class="field-group">
    <label for="sms-result-enabled">
      {{ t('campaignManagement.information.smsResultEnabled') }}
    </label>

    <select
      id="sms-result-enabled"
      v-model="campaign.smsResultEnabled"
    >
      <option :value="true">
        {{ t('common.enabled') }}
      </option>

      <option :value="false">
        {{ t('common.disabled') }}
      </option>
    </select>
  </div>

  <div class="field-group field-wide">
    <label for="result-sms-text">
      {{ t('campaignManagement.information.resultSmsText') }}
    </label>

    <textarea
      id="result-sms-text"
      v-model="campaign.resultSmsText"
      rows="4"
      :placeholder="t('campaignManagement.information.resultSmsPlaceholder')"
    ></textarea>

    <small>
      {{ t('campaignManagement.information.resultSmsHint') }}
    </small>
  </div>

  <div class="field-group field-wide">
    <label for="winner-notice-phone">
      {{ t('campaignManagement.information.winnerNoticePhone') }}
    </label>

    <input
      id="winner-notice-phone"
      v-model="campaign.winnerNoticePhone"
      type="tel"
      inputmode="numeric"
      maxlength="16"
      autocomplete="off"
      placeholder="84 123 4567"
    />

    <small>
      {{ t('campaignManagement.information.winnerNoticeHint') }}
    </small>
  </div>
</div>




        <div class="form-actions">
          <button
            type="button"
            class="outline-button"
            :disabled="isSavingCampaign || isLoadingCampaign"
            @click="cancelChanges"
          >
           {{ t('common.cancel') }}
          </button>

          <button
            type="button"
            class="primary-button"
            :disabled="isSavingCampaign || isLoadingCampaign"
            @click="saveCampaign"
          >
            <LoadingSpinner v-if="isSavingCampaign" />

{{
  isSavingCampaign
    ? t('campaignManagement.information.saving')
    : t('campaignManagement.information.saveChanges')
}}
          </button>
        </div>
      </section>

      <!-- Configuração dos prémios -->
      <section id="mgmt-prizes" class="management-card" data-section>
    <div class="section-heading">
  <div>
    <h2>{{ t('campaignManagement.prizes.title') }}</h2>

    <p>
      {{ t('campaignManagement.prizes.description') }}
    </p>
  </div>

 
</div>





        <!-- BANCO DE PRÉMIOS -->
        <div class="prize-bank">
          <div class="prize-bank-header">
            <h3>{{ t('campaignManagement.prizes.bankTitle') }}</h3>
            <span>{{ t('campaignManagement.prizes.bankDescription') }}</span>
          </div>

          <div class="prize-bank-form">
            <input
              v-model="newBankItemName"
              type="text"
             :placeholder="t('campaignManagement.prizes.bankPlaceholder')"
              @keyup.enter="saveBankItem"
            />

            <input
             v-model="newBankItemDescription"
             type="text"
             :placeholder="t('campaignManagement.prizes.bankDescriptionPlaceholder')"
             />

            <input
              v-model.number="newBankItemQuantity"
              type="number"
              min="1"
              class="prize-bank-quantity"
            />

            <button
              type="button"
              class="outline-button"
              :disabled="isSavingBankItem"
              @click="saveBankItem"
            >
             <LoadingSpinner v-if="isSavingBankItem" />

{{
  isSavingBankItem
    ? t('campaignManagement.information.saving')
    : editingBankItemId !== null
      ? t('common.saveChanges')
      : t('campaignManagement.prizes.addToBank')
}}
            </button>
          </div>

          <div class="prize-bank-list">
            <span
              v-if="prizeBank.length === 0"
              class="empty-message"
            >
           {{ t('campaignManagement.prizes.bankEmpty') }}
            </span>

            <div
  v-for="item in prizeBank"
  :key="item.id"
  class="prize-bank-chip"
>
  <div class="chip-info">
    <span class="chip-name">
      {{ item.nome }}
    </span>

    <span
      v-if="item.descricao"
      class="chip-description"
    >
      {{ item.descricao }}
    </span>
  </div>

  <span class="chip-quantity">
    ×{{ item.quantidade_padrao }}
  </span>


            <button
  type="button"
  class="chip-use"
  @click="editBankItem(item)"
>
  {{ t('common.edit') }}
</button>

<button
  type="button"
  class="chip-remove"
  :title="t('campaignManagement.prizes.removeFromBank')"
  @click="removeBankItem(item)"
>
  ×
</button>

</div>
          </div>
        </div>

        <div class="campaign-prizes-header">
  <h3>
    {{ t('campaignManagement.campaignPrizes.title') }}
  </h3>

  <button
    type="button"
    class="primary-button"
    @click="openCampaignPrizeForm"
  >
    {{ t('campaignManagement.prizes.addCampaignPrize') }}
  </button>
</div>

        <div class="table-wrapper">
  <table>
    <thead>
      <tr>
        <th>{{ t('campaignManagement.campaignPrizes.prize') }}</th>
        <th>{{ t('campaignManagement.campaignPrizes.mode') }}</th>
        <th>{{ t('campaignManagement.campaignPrizes.quantity') }}</th>
        <th>{{ t('campaignManagement.campaignPrizes.numbers') }}</th>
        <th>{{ t('campaignManagement.campaignPrizes.date') }}</th>
        <th>{{ t('common.actions') }}</th>
      </tr>
    </thead>

    <tbody>
      <tr
        v-for="item in campaignPrizes"
        :key="item.id"
      >
        <td>
          <strong>{{ item.nome }}</strong>
        </td>

        <td>
          {{
            item.modo_distribuicao === 'manual'
              ? t('campaignManagement.prizes.manual')
              : t('campaignManagement.prizes.random')
          }}
        </td>

        <td>
          {{ item.quantidade }}
        </td>

        <td>
          {{ item.numeros?.join(', ') || '-' }}
        </td>

        <td>
          {{
            item.data_programada
              ? item.data_programada.substring(0, 10)
              : '-'
          }}
        </td>

        <td>
          <div class="row-actions">
            <button
              type="button"
              class="edit-button"
              @click="editCampaignPrize(item)"
            >
              {{ t('common.edit') }}
            </button>

            <button
              type="button"
              class="remove-button"
              @click="removeCampaignPrize(item)"
              
            >
              {{ t('common.remove') }}
            </button>
          </div>
        </td>
      </tr>

      <tr v-if="campaignPrizes.length === 0">
        <td
          colspan="6"
          class="empty-message"
        >
          {{ t('campaignManagement.campaignPrizes.empty') }}
        </td>
      </tr>
    </tbody>
  </table>
</div>


      </section>

     <!-- Painel de controlo dos prémios -->
<section id="mgmt-prize-summary" class="management-card prize-summary-card" data-section>
  <div class="section-heading">
    <div>
      <h2>
  {{ t('campaignManagement.prizeSummary.title') }}
</h2>

<p>
  {{ t('campaignManagement.prizeSummary.description') }}
</p>
    </div>

   <input
  v-model="prizeSummarySearch"
  class="prize-summary-search"
  type="search"
 :placeholder="t('campaignManagement.prizeSummary.search')"
  autocomplete="off"
/>
  </div>

<div class="table-wrapper prize-summary-scroll">
    <table>
      <thead>
        <tr>
          <th>{{ t('campaignManagement.prizeSummary.prizeName') }}</th>
<th>{{ t('campaignManagement.prizeSummary.totalQuantity') }}</th>
<th>{{ t('campaignManagement.prizeSummary.assignedQuantity') }}</th>
<th>{{ t('campaignManagement.prizeSummary.remainingQuantity') }}</th>
<th>ID</th>
        </tr>
      </thead>

      <tbody>
        <tr
          v-for="prize in filteredPrizeSummary"
          :key="prize.id"
        >
          <td class="prize-name">
            {{ prize.nome || '-' }}
          </td>

          <td>{{ prize.quantidade_total ?? 0 }}</td>
          <td>{{ prize.quantidade_atribuida ?? 0 }}</td>
          <td>{{ prize.quantidade_remanescente ?? 0 }}</td>
          <td>{{ prize.id ?? '-' }}</td>
        </tr>

        <tr
  v-if="prizeSummary.length > 0"
  class="totals-row"
>
  <td>
    <strong>
      {{ t('campaignManagement.prizeSummary.total') }}
    </strong>
  </td>

  <td>
    <strong>{{ totalPrizeQuantity }}</strong>
  </td>

  <td>
    <strong>{{ totalAssignedQuantity }}</strong>
  </td>

  <td>
    <strong>{{ totalRemainingQuantity }}</strong>
  </td>

  <td>-</td>
</tr>

        <tr v-if="isLoadingPrizeSummary && filteredPrizeSummary.length === 0">
          <td
            colspan="5"
            class="empty-message"
          >
         <LoadingSpinner color="purple" :size="16" />
{{ t('common.loading') }}
          </td>
        </tr>

        <tr v-else-if="filteredPrizeSummary.length === 0">
          <td
            colspan="5"
            class="empty-message"
          >
            {{ t('campaignManagement.prizeSummary.empty') }}
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</section> 

      <!-- Controlo da campanha -->
      <section id="mgmt-control" class="management-card" data-section>
        <div class="section-heading">
          <div>
           <h2>{{ t('campaignManagement.control.title') }}</h2>

            <p>
              {{ t('campaignManagement.control.description') }}
            </p>
          </div>
        </div>

        <div class="control-grid">
          <button
            type="button"
            class="control-button activate-button"
            :disabled="isActivatingCampaign"
            @click="activateCampaign"
          >
            <span class="control-icon">
              <LoadingSpinner v-if="isActivatingCampaign" color="purple" />
              <template v-else>▶</template>
            </span>

            <span>
              <strong>{{ t('campaignManagement.control.activate') }}</strong>
            <small>
  {{ t('campaignManagement.control.activateHint') }}
</small>
            </span>
          </button>

          <button
            type="button"
            class="control-button pause-button"
            :disabled="isPausingCampaign"
            @click="pauseCampaign"
          >
            <span class="control-icon">
              <LoadingSpinner v-if="isPausingCampaign" color="purple" />
              <template v-else>Ⅱ</template>
            </span>

            <span>
             <strong>
  {{ t('campaignManagement.control.pause') }}
</strong>

<small>
  {{ t('campaignManagement.control.pauseHint') }}
</small>
            </span>
          </button>

          <button
            type="button"
            class="control-button close-button"
            @click="closeCampaign"
          >
            <span class="control-icon">■</span>

            <span>
              <strong>{{ t('campaignManagement.control.close') }}</strong>
             <small>
  {{ t('campaignManagement.control.preventNewEntries') }}
</small>
            </span>
          </button>

          <button
            type="button"
            class="control-button reset-button"
            @click="resetCampaign"
          >
            <span class="control-icon">↻</span>

            <span>
              <strong>{{ t('campaignManagement.control.restart') }}</strong>
             <small>
  {{ t('campaignManagement.control.restartHint') }}
</small>
            </span>
          </button>
        </div>
      </section>

    </main>

        

         

         


          <!-- Modal adicionar/editar prémio da campanha -->
<div
  v-if="showCampaignPrizeForm"
  class="modal-overlay"
>
  <section class="prize-modal">
    <div class="modal-stripe">
      <div class="modal-accent"></div>
    </div>

    <div class="modal-content">
      <h2>
        {{
          editingCampaignPrizeId !== null
            ? t('campaignManagement.campaignPrizeModal.editTitle')
            : t('campaignManagement.campaignPrizeModal.addTitle')
        }}
      </h2>

      <div class="field-group">
        <label for="campaign-prize-bank">
          {{ t('campaignManagement.campaignPrizeModal.prize') }}
        </label>

        <select
          id="campaign-prize-bank"
          v-model="campaignPrizeForm.prizeBankId"
        >
          <option value="" disabled>
            {{ t('campaignManagement.campaignPrizeModal.selectPrize') }}
          </option>

          <option
            v-for="item in prizeBank"
            :key="item.id"
            :value="item.id"
          >
            {{ item.nome }}
          </option>
        </select>
      </div>

      <div class="field-group">
        <label for="campaign-prize-mode">
          {{ t('campaignManagement.campaignPrizeModal.mode') }}
        </label>

        <select
          id="campaign-prize-mode"
          v-model="campaignPrizeForm.distributionMode"
        >
          <option value="" disabled>
            {{ t('campaignManagement.campaignPrizeModal.selectMode') }}
          </option>

          <option value="manual">
            {{ t('campaignManagement.prizes.manual') }}
          </option>

          <option value="aleatorio">
            {{ t('campaignManagement.prizes.random') }}
          </option>
        </select>
      </div>

      <!-- MANUAL -->
      <template v-if="campaignPrizeForm.distributionMode === 'manual'">
        <div class="field-group">
          <label for="campaign-prize-number">
            {{ t('campaignManagement.campaignPrizeModal.winningNumber') }}
          </label>

          <input
            id="campaign-prize-number"
            v-model.number="campaignPrizeForm.winningNumber"
            type="number"
            min="1"
            :max="campaign.totalNumbers"
          />
        </div>
      </template>

      <!-- ALEATÓRIO -->
      <template v-if="campaignPrizeForm.distributionMode === 'aleatorio'">
        <div class="field-group">
          <label for="campaign-prize-quantity">
            {{ t('campaignManagement.campaignPrizeModal.quantity') }}
          </label>

         <input
  id="campaign-prize-quantity"
  v-model.number="campaignPrizeForm.quantity"
  type="number"
  min="1"
:max="selectedBankPrizeRemainingQuantity"
/>
        </div>

        <div class="field-group">
          <label for="campaign-prize-logic">
            {{ t('campaignManagement.campaignPrizeModal.randomnessLogic') }}
          </label>

          <select
            id="campaign-prize-logic"
            v-model="campaignPrizeForm.randomnessLogic"
          >
            <option value="uniforme">
              {{ t('campaignManagement.prizes.randomTable.uniform') }}
            </option>

            <option value="aritmetica">
              {{ t('campaignManagement.prizes.randomTable.arithmetic') }}
            </option>

            <option value="geometrica">
              {{ t('campaignManagement.prizes.randomTable.geometric') }}
            </option>
          </select>
        </div>
      </template>

      <div class="field-group">
        <label for="campaign-prize-date">
          {{ t('campaignManagement.campaignPrizeModal.scheduledDate') }}
        </label>

        <input
          id="campaign-prize-date"
          v-model="campaignPrizeForm.scheduledDay"
          type="date"
        />
      </div>

      <div class="modal-actions">
        <button
          type="button"
          class="outline-button"
          @click="closeCampaignPrizeForm"
        >
          {{ t('common.cancel') }}
        </button>

        <button
  type="button"
  class="primary-button"
  @click="saveCampaignPrize"
>
  {{ t('common.save') }}
</button>
      </div>
    </div>
  </section>
</div>

         
   

    <footer class="bottom-stripe">
      <div class="bottom-accent"></div>
    </footer>
  </div>
</template>

<style scoped>
* {
  box-sizing: border-box;
}

.management-page {
  width: 100%;
  height: 100vh;
  height: 100dvh;
  overflow-y: auto;
  overflow-x: hidden;
  display: flex;
  flex-direction: column;
  background: #faf7f8;
  color: #111827;
  font-family: Arial, Helvetica, sans-serif;
}

.top-header {
  position: sticky;
  top: 0;
  z-index: 30;
  overflow: hidden;
  flex-shrink: 0;
  box-shadow: 0 4px 18px rgba(40, 2, 16, 0.18);
  background: #840435;
}

.header-accent {
  position: absolute;
  top: 0;
  right: 0;
  width: 230px;
  height: 100%;
  background: #6a032a;
  clip-path: polygon(34% 0, 100% 0, 100% 100%, 0 100%);
}

.header-content {
  position: relative;
  z-index: 1;
  width: 100%;
  min-height: 130px;
  padding: 26px 42px 22px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 30px;
}

.title-area {
  display: flex;
  align-items: center;
  gap: 17px;
}

.title-area h1 {
  margin: 0;
  color: #ffffff;
  font-size: 30px;
}

.title-area p {
  margin: 7px 0 0;
  color: rgba(255, 255, 255, 0.62);
  font-size: 14px;
}

.status-area {
  position: relative;
  z-index: 2;
  text-align: right;
}

.status-area > span {
  display: block;
  margin-bottom: 7px;
  color: rgba(255, 255, 255, 0.65);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.8px;
  text-transform: uppercase;
}

.campaign-status {
  display: inline-block;
  padding: 8px 14px;
  border-radius: 20px;
  font-size: 13px;
}

.campaign-status.active {
  background: #dcfce7;
  color: #166534;
}

.campaign-status.paused {
  background: #fef3c7;
  color: #92400e;
}

.campaign-status.closed {
  background: #fee2e2;
  color: #991b1b;
}

.management-content {
  width: 100%;
  max-width: 1450px;
  flex: 1;
  margin: 0 auto;
  padding: 30px 38px 42px;
}

.management-card {
  margin-bottom: 24px;
  overflow: hidden;
  border: 1px solid #ece4e7;
  border-radius: 9px;
  background: #ffffff;
  box-shadow: 0 2px 9px rgba(132, 4, 53, 0.05);
}

.section-heading {
  padding: 21px 24px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 24px;
  border-bottom: 1px solid #f1eaed;
}

.section-heading h2 {
  margin: 0;
  color: #111827;
  font-size: 20px;
}

.section-heading p {
  margin: 5px 0 0;
  color: #9ca3af;
  font-size: 13px;
}

.form-grid {
  padding: 24px;
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 19px;
}

.field-wide {
  grid-column: span 2;
}

.field-group label {
  display: block;
  margin-bottom: 7px;
  color: #374151;
  font-size: 13px;
  font-weight: 700;
}

.field-group input,
.field-group select {
  width: 100%;
  min-height: 45px;
  padding: 10px 12px;
  border: 1px solid #d1d5db;
  border-radius: 7px;
  background: #ffffff;
  color: #111827;
  outline: none;
  font-size: 14px;
}

.field-group input:focus,
.field-group select:focus {
  border-color: #840435;
  box-shadow: 0 0 0 2px rgba(132, 4, 53, 0.07);
}

.status-readonly {
  min-height: 45px;
  padding: 6px 0;
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 4px;
}

.status-readonly small {
  color: #9ca3af;
  font-size: 11px;
}

.form-actions {
  padding: 0 24px 24px;
  display: flex;
  justify-content: flex-end;
  gap: 10px;
}

.prize-bank {
  margin: 24px 24px 28px;
  padding: 18px 20px;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
  background: #fafaff;
}

.prize-bank-header {
  margin-bottom: 14px;
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.prize-bank-header h3 {
  margin: 0;
  color: #840435;
  font-size: 15px;
}

.prize-bank-header span {
  color: #9ca3af;
  font-size: 12px;
}

.prize-bank-form {
  display: flex;
  gap: 10px;
  margin-bottom: 14px;
}

.prize-bank-form input[type='text'] {
  flex: 1;
}

.prize-bank-quantity {
  width: 90px;
}

.prize-bank-form input {
  min-height: 42px;
  padding: 0 12px;
  border: 1px solid #e9dfe3;
  border-radius: 7px;
  font-size: 13px;
}

.prize-bank-list {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
}

.prize-bank-chip {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 7px 8px 7px 14px;
  border: 1px solid #e9dfe3;
  border-radius: 999px;
  background: #ffffff;
  transition: box-shadow 0.15s ease, border-color 0.15s ease;
}

.prize-bank-chip:hover {
  border-color: #f3c3d4;
  box-shadow: 0 2px 8px rgba(132, 4, 53, 0.08);
}

.sms-settings {
  grid-column: 1 / -1;

  margin: 20px 24px 24px;
  padding-top: 24px;

  border-top: 1px solid #e5e7eb;

  display: grid;
  grid-template-columns: 1fr 2fr;
  gap: 20px;
  align-items: start;
}

.chip-name {
  color: #840435;
  font-size: 13px;
  font-weight: 700;
}

.chip-quantity {
  color: #9ca3af;
  font-size: 12px;
}

.chip-use {
  padding: 4px 10px;
  border: 1px solid #f3c3d4;
  border-radius: 999px;
  background: #fbeef3;
  color: #840435;
  font-size: 11px;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}

.chip-use:hover {
  background: #f8dfe8;
}

.chip-remove {
  width: 20px;
  height: 20px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: 0;
  border-radius: 50%;
  background: #fee2e2;
  color: #b91c1c;
  font-size: 14px;
  line-height: 1;
  cursor: pointer;
}

.chip-remove:hover {
  background: #fecaca;
}

.primary-button,
.outline-button {
  min-height: 42px;
  padding: 0 17px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  border-radius: 7px;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}

.primary-button:disabled,
.outline-button:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.primary-button {
  border: 1px solid #840435;
  background: #840435;
  color: #ffffff;
}

.primary-button:hover:not(:disabled) {
  background: #4a021d;
}

.outline-button {
  border: 1px solid #d1d5db;
  background: #ffffff;
  color: #4b5563;
}

.outline-button:hover:not(:disabled) {
  background: #f9fafb;
}

.table-wrapper {
  width: 100%;
  overflow-x: auto;
}

table {
  width: 100%;
  min-width: 900px;
  border-collapse: collapse;
}

th {
  padding: 14px 17px;
  background: #f8f8fc;
  color: #6b7280;
  text-align: left;
  font-size: 11px;
  letter-spacing: 0.5px;
  text-transform: uppercase;
}

td {
  padding: 15px 17px;
  border-top: 1px solid #f0f0f5;
  color: #4b5563;
  font-size: 13px;
}

tbody tr:hover {
  background: #fafafe;
}

.winning-number,
.prize-name {
  color: #840435;
  font-weight: 700;
}

.prize-status {
  display: inline-block;
  padding: 5px 9px;
  border-radius: 20px;
  font-size: 11px;
  font-weight: 700;
}

.prize-status.available {
  background: #fbeef3;
  color: #6a032a;
}

.prize-status.assigned {
  background: #fff7ed;
  color: #c2410c;
}

.prize-status.delivered {
  background: #ecfdf5;
  color: #047857;
}

.row-actions {
  display: flex;
  gap: 7px;
}

.edit-button,
.remove-button {
  min-height: 33px;
  padding: 0 11px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}

.edit-button {
  border: 1px solid #840435;
  background: #ffffff;
  color: #840435;
}

.remove-button {
  border: 1px solid #fecaca;
  background: #ffffff;
  color: #dc2626;
}

.empty-message {
  padding: 30px;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 9px;
  color: #9ca3af;
  text-align: center;
}

.control-grid {
  padding: 24px;
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 14px;
}

.control-button {
  min-height: 100px;
  padding: 18px;
  display: flex;
  align-items: center;
  gap: 14px;
  border-radius: 8px;
  background: #ffffff;
  text-align: left;
  cursor: pointer;
}

.control-button:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.control-icon {
  width: 42px;
  height: 42px;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  font-size: 18px;
  font-weight: 700;
}

.control-button strong {
  display: block;
  margin-bottom: 5px;
  font-size: 14px;
}

.control-button small {
  color: #9ca3af;
  font-size: 11px;
  line-height: 1.4;
}

.activate-button {
  border: 1px solid #bbf7d0;
  color: #166534;
}

.activate-button .control-icon {
  background: #dcfce7;
}

.pause-button {
  border: 1px solid #fde68a;
  color: #92400e;
}

.pause-button .control-icon {
  background: #fef3c7;
}

.close-button {
  border: 1px solid #fecaca;
  color: #991b1b;
}

.close-button .control-icon {
  background: #fee2e2;
}

.reset-button {
  border: 1px solid #d1d5db;
  color: #4b5563;
}

.reset-button .control-icon {
  background: #f3f4f6;
}


.distribution-settings {
  padding: 22px 24px;
  display: grid;
  grid-template-columns: 300px 1fr;
  align-items: end;
  gap: 24px;
  border-bottom: 1px solid #f1eaed;
}

.distribution-info {
  min-height: 45px;
  padding: 11px 15px;
  display: flex;
  align-items: center;
  border: 1px solid #f3c3d4;
  border-radius: 7px;
  background: #fdf2f6;
  color: #6a032a;
  font-size: 13px;
  line-height: 1.5;
}

.modal-overlay {
  position: fixed;
  inset: 0;
  z-index: 1000;
  padding: 24px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(17, 24, 39, 0.45);
}

.prize-modal {
  width: 100%;
  max-width: 420px;
  overflow: hidden;
  border: 1px solid #e9dfe3;
  border-radius: 10px;
  background: #ffffff;
  box-shadow: 0 10px 30px rgba(17, 24, 39, 0.16);
}

.modal-stripe {
  position: relative;
  height: 25px;
  overflow: hidden;
  background: #840435;
}

.modal-accent {
  position: absolute;
  top: 0;
  right: 0;
  width: 100px;
  height: 100%;
  background: #6a032a;
  clip-path: polygon(35% 0, 100% 0, 100% 100%, 0 100%);
}

.modal-content {
  padding: 28px 30px 30px;
  background: #ffffff;
}

.modal-content h2 {
  margin: 0 0 25px;
  color: #111827;
  text-align: center;
  font-size: 23px;
}

.modal-content .field-group {
  margin-bottom: 16px;
}

.modal-actions {
  margin-top: 25px;
  display: flex;
  justify-content: flex-end;
  gap: 10px;
}

.bottom-stripe {
  position: relative;
  width: 100%;
  height: 11px;
  flex-shrink: 0;
  overflow: hidden;
  background: #840435;
}

.bottom-accent {
  position: absolute;
  top: 0;
  right: 0;
  width: 180px;
  height: 100%;
  background: #6a032a;
  clip-path: polygon(22% 0, 100% 0, 100% 100%, 0 100%);
}

.table-wrapper select,
.table-wrapper input {
  width: 100%;
  min-height: 38px;
  padding: 7px 10px;
  border: 1px solid #d1d5db;
  border-radius: 6px;
  background: #ffffff;
  color: #111827;
  font-size: 13px;
}

.prize-table-actions {
  padding: 18px 24px;
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  border-top: 1px solid #f1eaed;
}


@media (max-width: 1050px) {
  .form-grid {
    grid-template-columns: repeat(2, 1fr);
  }

  .control-grid,
  .reports-grid {
    grid-template-columns: repeat(2, 1fr);
  }
}

@media (max-width: 900px) {
  .header-content {
    padding-left: 64px;
  }
}

@media (max-width: 650px) {
  .header-content {
    padding: 24px 20px 24px 64px;
    align-items: flex-start;
    flex-direction: column;
  }
.distribution-settings {
  grid-template-columns: 1fr;
}
  .status-area {
    text-align: left;
  }

  .management-content {
    padding: 20px 15px 30px;
  }

  .section-heading {
    align-items: flex-start;
    flex-direction: column;
  }

  .form-grid,
  .control-grid,
  .reports-grid {
    grid-template-columns: 1fr;
  }

  .field-wide {
    grid-column: span 1;
  }

  .title-area h1 {
    font-size: 25px;
  }
}

.prize-summary-search {
  width: 210px;
  height: 42px;
  padding: 0 13px;
  border: 1px solid #d1d5db;
  border-radius: 7px;
  outline: none;
  font-size: 13px;
  background: #ffffff;
}

.prize-summary-search:focus {
  border-color: #840435;
}

.totals-row {
  background: #f8f8fc;
}

.totals-row td {
  border-top: 2px solid #e4d9dd;
  color: #840435;
  font-weight: 700;
}

.field-group textarea {
  width: 100%;
  min-height: 100px;
  padding: 10px 12px;
  border: 1px solid #d1d5db;
  border-radius: 7px;
  background: #ffffff;
  color: #111827;
  outline: none;
  font-size: 14px;
  resize: vertical;
}

.field-group textarea:focus {
  border-color: #840435;
  box-shadow: 0 0 0 2px rgba(132, 4, 53, 0.07);
}

.field-group small {
  display: block;
  margin-top: 6px;
  color: #9ca3af;
  font-size: 11px;
}

.chip-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.chip-description {
  max-width: 220px;
  overflow: hidden;
  color: #9ca3af;
  font-size: 11px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.campaign-prizes-header {
  padding: 20px 24px 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.campaign-prizes-header h3 {
  margin: 0;
  color: #840435;
  font-size: 16px;
}

.prize-summary-scroll {
  max-height: 420px;
  overflow-y: auto;
  overflow-x: auto;
}

.prize-summary-scroll thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #f8f8fc;
}

.campaign-prizes-header {
  padding: 20px 24px 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.campaign-prizes-header h3 {
  margin: 0;
  color: #840435;
  font-size: 16px;
}


.slug-field {
  display: flex;
  align-items: stretch;
  overflow: hidden;
  border: 1px solid #e9dfe3;
  border-radius: 7px;
  background: #ffffff;
}

.slug-field:focus-within {
  outline: 2px solid #840435;
  outline-offset: 1px;
}

.slug-field input {
  min-width: 0;
  flex: 1;
  border: none !important;
  border-radius: 0 !important;
  box-shadow: none !important;
}

.slug-field input:focus {
  outline: none;
}

.slug-prefix,
.slug-suffix {
  display: flex;
  align-items: center;
  padding: 0 10px;
  background: #faf7f8;
  color: #6b7280;
  font-size: 13px;
  white-space: nowrap;
}

.slug-help {
  display: block;
  margin-top: 6px;
  color: #6b7280;
  font-size: 12px;
}

.slug-current {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 12px;
  margin-top: 8px;
}

.slug-current a {
  color: #840435;
  font-size: 14px;
  font-weight: 700;
  word-break: break-all;
}

.slug-copy {
  min-height: 30px;
  padding: 0 12px;
  border: 1px solid #e9dfe3;
  border-radius: 6px;
  background: #ffffff;
  color: #840435;
  font-family: inherit;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}

.slug-copy:hover {
  background: #fbeef3;
}

@media (max-width: 600px) {
  .slug-prefix {
    display: none;
  }
}
.share-preview {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-width: 600px;
  margin-top: 16px;
  padding: 14px;
  border: 1px solid #e9dfe3;
  border-radius: 8px;
  background: #faf7f8;
}

.share-title {
  color: #374151;
  font-size: 13px;
  font-weight: 700;
}

.share-preview img {
  width: 100%;
  height: auto;
  border: 1px solid #e9dfe3;
  border-radius: 6px;
  background: #ffffff;
}

.share-preview small {
  color: #6b7280;
  font-size: 12px;
}

.share-preview a {
  align-self: flex-start;
  color: #840435;
  font-size: 13px;
  font-weight: 700;
}

.share-pending {
  margin: 0;
  padding: 18px;
  border: 1px dashed #e2d6db;
  border-radius: 6px;
  color: #6b7280;
  font-size: 13px;
}
</style>