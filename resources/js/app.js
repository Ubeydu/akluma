import Alpine from 'alpinejs';
import { registerAdminInbox } from './admin-inbox';
import { amountEcho, cleanAmount, cleanField, formatAmount, registerAmountEchoes } from './amount-input';
import { registerCopyEmailButtons } from './copy-email';
import { registerCurrencyPicker } from './currency-picker';
import { registerFaqSearch } from './faq-search';
import { registerImageViewer } from './image-viewer';
import { passwordRuleMet, registerPasswordForm } from './password-rules';
import { registerReplanForm } from './replan-form';
import { registerSupportChat } from './support-chat';
import { registerTimezoneDeviceHint } from './timezone-match';
import { registerTimezonePicker } from './timezone-picker';

window.Alpine = Alpine;
window.passwordRuleMet = passwordRuleMet;
// Inline handlers and Alpine expressions in the views reach the amount functions through this (#1139)
window.aklumaAmount = { clean: cleanAmount, field: cleanField, format: formatAmount, echo: amountEcho };

registerPasswordForm(Alpine);
registerCurrencyPicker(Alpine);
registerTimezonePicker(Alpine);
registerTimezoneDeviceHint(Alpine);
registerSupportChat(Alpine);
registerFaqSearch(Alpine);
registerImageViewer(Alpine);
registerAdminInbox(Alpine);
registerReplanForm(Alpine);

Alpine.start();

registerCopyEmailButtons();
registerAmountEchoes();
