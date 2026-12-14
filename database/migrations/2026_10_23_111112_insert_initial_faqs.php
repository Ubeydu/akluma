<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The first FAQ content for the public page (#350), as the owner reviewed it in the admin
     * on 2026-10-23: one list per locale, in page order, all published. A row whose locale and
     * question already exist is left alone, so running this twice adds nothing. Later edits
     * happen at /admin/faqs, not here.
     */
    public function up(): void
    {
        $now = now();

        foreach ($this->faqs() as $locale => $faqs) {
            foreach ($faqs as $index => [$question, $answer]) {
                $exists = DB::table('faqs')
                    ->where('locale', $locale)
                    ->where('question', $question)
                    ->exists();

                if ($exists) {
                    continue;
                }

                DB::table('faqs')->insert([
                    'question' => $question,
                    'answer' => $answer,
                    'locale' => $locale,
                    'sort_order' => $index + 1,
                    'is_published' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     *
     * Deletes only rows that still match a question this migration inserted. A row the admin
     * has since edited or added is kept.
     */
    public function down(): void
    {
        foreach ($this->faqs() as $locale => $faqs) {
            DB::table('faqs')
                ->where('locale', $locale)
                ->whereIn('question', array_column($faqs, 0))
                ->delete();
        }
    }

    /**
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private function faqs(): array
    {
        return [
            'en' => [
                ['Is Akluma a savings tracker or a budget app?', 'Akluma is a savings tracker, not a budget app. It does not track your spending or sort it into categories. Each savings goal gets its own piggy bank, where you record what you put aside for it.

With a plan, Akluma turns your goal into a savings schedule and emails you on each saving day. With a classic piggy bank, you add or take out money whenever you like, and email reminders are optional.'],
                ['Is Akluma free? Are there ads?', 'Yes, Akluma is free right now. You do not need a credit card to sign up. There are no ads.

If any of this is going to change, I will email you in advance.'],
                ['Do I have to connect my bank account?', 'No, Akluma never connects to a bank and never asks for your bank login or card details. Since nothing is linked, you can use it with any bank, several accounts, or cash at home.

You enter each amount yourself. With a plan, reminders tell you when to save, and one larger amount can cover several saving days at once.'],
                ['Does Akluma hold my money or pay interest?', 'No. Akluma does not hold, move, or invest your money, so it pays no interest. Your savings stay where you keep them: in a bank account or as cash at home.

A piggy bank in Akluma is a record of what you put aside, not an account. While your piggy bank is active, record any money you take out of your savings as a withdrawal in that piggy bank so the totals match.'],
                ['How does Akluma work out how much to save?', 'With a plan, you enter your goal and choose either a target date or an amount to save each time. If you choose a date, Akluma calculates how much to save each time and rounds it up, so the total may be slightly above your goal. If you enter how much you can save each time, Akluma tells you when you will reach your goal.

Either way, you can compare the daily, weekly, monthly, and yearly options available for your plan before choosing one. If you have already saved some money, enter it as a starting amount so Akluma plans only for the rest.'],
                ['What\'s the difference between a plan and a classic piggy bank?', 'With a plan, you set a goal and choose either a target date or an amount to save each time. Akluma creates a schedule, emails you on each saving day, and shows when you will reach your goal. A classic piggy bank has no schedule: you add or take out money whenever you like, with an optional target and reminder.

You choose the type when you create a piggy bank and cannot change it later, but you can have both types at once. A classic piggy bank cannot be paused and stays open until you mark it done, empty it, or cancel it.'],
                ['Which currencies can I use?', 'Akluma supports 152 currencies, and you choose one for each piggy bank when you create it. You can save in several currencies at once, but you cannot change a piggy bank\'s currency later. Your account currency is the default for new piggy banks.

For currencies normally used without decimals, such as the Japanese yen, enter whole amounts; other currencies allow up to two decimal places. Akluma does not convert between currencies, so totals are shown separately for each one.'],
                ['Can I save for several goals at once? Is there a limit?', 'Yes. Each goal gets its own piggy bank, and you can have up to 10 active or paused piggy banks in total. Piggy banks that are done or cancelled do not count toward the limit, and neither do drafts.

To see several goals together, group their piggy banks in a vault, which shows a combined total for each currency. Your dashboard also shows your goals and savings for each currency.'],
                ['Why use Akluma instead of a spreadsheet?', 'A spreadsheet can track your savings if you set it up and keep it up to date. Akluma calculates the amount and date, lists every saving day, sends email reminders, and shows whether your plan will still reach your goal. It also works on your phone, with no formulas to write.

Either way, you need to record what you put aside. A spreadsheet is still a better fit if you want your own layout, need to work offline, or want to export your data, which Akluma cannot do yet.'],
                ['Can I use Akluma for sinking funds?', 'Yes. A sinking fund is money put aside for a known future cost, such as yearly insurance, car repairs, or a trip. A plan with a target date is built for this: Akluma works out how much to put aside each time so the money is there by that date.

Give each fund its own piggy bank, and group them in a vault to see them together. For an expense that comes up every year, start a new plan once the current one is done.'],
                ['Can I use Akluma on my phone and other devices?', 'Yes, Akluma works in any web browser on a phone or computer, using the same account across devices. On Android, you can also install the Akluma app from Google Play. There is no iPhone app, but Akluma works in Safari on an iPhone.

Your piggy banks are saved in your account, not on your phone, so you lose nothing if you change phones. Akluma needs an internet connection to work.'],
                ['Can I try it without an account?', 'Yes, you can set up a piggy bank from start to finish without an account and see a plan\'s full savings schedule. To save the piggy bank and get reminders, you need a free account. You can sign up with a code sent by email, with Google, or with a password.

Your plan stays in the same browser while you sign up. Once a plan is ready, you can also save it as a draft with just your email address.'],
                ['Is my data safe, and can I delete it?', 'Akluma never sees your bank or card details, and I never sell your data. Your data is stored in Paris, France, apart from pictures you send in the chat. Privacy-friendly analytics that use no cookies count visitors who are not signed in and count each new signup once.

The Delete Account button on your Profile page deletes your account and its contents immediately, with remaining copies in backups and email logs deleted within 45 days. There is no export button yet, so email me at contact@akluma.com before deleting your account if you want a copy of your data.'],
                ['When do reminder emails arrive, and can I pick the day?', 'Reminder emails arrive at 9 am in your local time on each saving day of a plan. With a weekly or monthly plan, you can pick the day, such as the day after payday, and change it later while the plan is active. There is no option for every two weeks or twice a month.

A classic piggy bank can have an optional weekly or monthly reminder at the same time, on a day you choose. If emails arrive at the wrong time, send me a message in the chat, and I will correct the time zone Akluma saved when you signed up.'],
                ['How do I stop reminder emails?', 'To stop all reminders, open your Profile page, go to Notification Preferences, and untick the email checkbox. The change is saved right away.

To stop reminders for one plan, pause it; reminders stay off until you resume it. You can also cancel the plan, but cancellation is permanent. For a classic piggy bank, turn off the reminder in its settings.'],
                ['What if I miss a saving day?', 'The missed saving stays on your schedule, and the dashboard shows your plan in its "Past due savings" card. You can mark it as saved later, with the amount you actually put aside.

If a later saving is still to come, you can also skip this one: Akluma spreads its amount over the savings still to come, keeping your goal and end date the same. A skip cannot be undone. For a longer break, pause the plan; when you resume it, Akluma gives new dates to the missed savings and any pending savings after them.'],
                ['I entered the wrong amount. How do I fix it?', 'You cannot edit or delete an entry, but you can correct it. For a plan, untick any saving you marked by mistake, then mark it again with the correct amount if needed. If you took too much out of a plan, add it back and choose Extra money when Akluma asks what the money is for.

For a classic piggy bank, take out an amount added by mistake, or add back an amount taken out by mistake. You can make corrections while the piggy bank is active, but once an entry completes a plan, that completion cannot be undone.'],
                ['Can I change a piggy bank after creating it?', 'You can rename a piggy bank and edit its details at any time. For an active plan, Recalculate Saving Schedule lets you change how much you save each time, which may also change the number of remaining scheduled savings and the end date. You cannot change a plan\'s goal amount, but you can cancel the plan and start a new one using what you have already saved as the starting amount.

For a classic piggy bank, you can change or remove the target while it is active. You cannot change the currency, the type of piggy bank, or a plan\'s saving frequency.'],
                ['Can I delete a piggy bank?', 'You cannot delete a piggy bank, but you can cancel it while it is active or paused, and cancellation is permanent. Cancelling stops its reminders, frees up a place within the limit of 10 piggy banks, and removes it from its vault. It stays in your list with its history, marked as cancelled.

If you need a break from a plan, pause it instead. When you no longer need a classic piggy bank, you can mark it done or empty it.'],
                ['What happens when I reach my goal?', 'For a plan, Akluma automatically marks the piggy bank as done, records the date you reached your goal, and stops its reminders. When a classic piggy bank reaches its target, it shows a small celebration and turns off its reminder, then stays open until you mark it done or empty it.

Piggy banks that are done stay in your list and no longer count toward the limit of 10. Your money is still where you kept it, ready to spend. Akluma does not send an email when you reach a goal.'],
                ['Can I share a piggy bank with my partner?', 'Not yet. For now, each piggy bank belongs to one account. I plan to add shared piggy banks, where two or more people save toward one goal. Until then, each of you can keep a piggy bank for your own share of the goal.'],
            ],
            'fr' => [
                ['Akluma est-il gratuit ? Y a-t-il de la publicité ?', 'Oui, Akluma est gratuit pour le moment. Vous n\'avez pas besoin de carte bancaire pour vous inscrire. Il n\'y a pas de publicité.

Si cela doit changer un jour, je vous préviendrai par e-mail.'],
                ['Dois-je connecter mon compte bancaire ?', 'Non. Akluma ne se connecte à aucune banque et ne vous demande jamais vos identifiants bancaires ni votre numéro de carte. Vous pouvez donc l\'utiliser avec n\'importe quelle banque, plusieurs comptes, le Mobile Money ou des espèces chez vous.

Vous saisissez vous-même chaque montant. Avec un plan, des rappels vous indiquent quand épargner, et un montant plus important peut couvrir plusieurs échéances à la fois.'],
                ['Akluma garde-t-il mon argent ou me verse-t-il des intérêts ?', 'Non. Akluma ne garde pas votre argent, ne le transfère pas et ne l\'investit pas : il ne vous verse donc aucun intérêt. Votre épargne reste là où vous la gardez : sur un compte bancaire, sur un compte d\'épargne ou en espèces chez vous.

Une tirelire Akluma ne contient pas d\'argent : elle sert à noter ce que vous mettez de côté. Quand vous puisez dans votre épargne, retirez aussi le même montant de la tirelire si elle est active, pour que les totaux correspondent.'],
                ['Akluma suit-il mes dépenses ?', 'Non. Akluma est un outil de suivi d\'épargne : il ne suit pas vos dépenses et ne classe pas vos achats par catégorie. Chaque objectif a sa propre tirelire, où vous notez ce que vous mettez de côté.

Avec un plan, Akluma transforme votre objectif en calendrier d\'épargne et vous envoie un e-mail à chaque échéance. Avec une tirelire classique, vous ajoutez ou retirez de l\'argent quand vous voulez, et les rappels par e-mail sont facultatifs.'],
                ['Comment savoir combien épargner chaque mois avec Akluma ?', 'Avec un plan, vous indiquez votre objectif, puis vous choisissez une date ou le montant que vous pouvez épargner à chaque échéance. Avec une date, Akluma calcule le montant à chaque échéance et l\'arrondit vers le haut : le total peut donc dépasser légèrement votre objectif. Avec un montant, il calcule la date à laquelle vous atteindrez votre objectif. Dans les deux cas, vous comparez les rythmes possibles avant de choisir : chaque jour, chaque semaine, chaque mois ou chaque année.

Si vous avez déjà mis de l\'argent de côté, indiquez ce montant : Akluma ne planifie que le reste, sans tenir compte des intérêts ni de l\'inflation.'],
                ['Plan d\'épargne ou tirelire classique : quelle différence ?', 'Avec un plan, vous fixez un objectif, puis vous choisissez une date ou un montant à épargner à chaque échéance. Akluma établit un calendrier, vous envoie un e-mail à chaque échéance et vous indique la date de fin. Une tirelire classique n\'a pas de calendrier : vous ajoutez ou retirez de l\'argent quand vous voulez, avec un objectif et un rappel si vous le souhaitez.

Vous choisissez le type de tirelire à sa création et ne pouvez plus en changer, mais vous pouvez utiliser les deux types en même temps. Une tirelire classique ne peut pas être mise en pause et reste ouverte jusqu\'à ce que vous la marquiez comme terminée, la vidiez ou l\'annuliez.'],
                ['Pourquoi un suivi d\'épargne en ligne plutôt qu\'un tableau Excel ?', 'Un tableau Excel permet de suivre votre épargne si vous le créez et le tenez à jour. Akluma calcule le montant et la date, affiche chaque échéance, vous envoie des rappels par e-mail et vous indique si votre plan permet encore d\'atteindre votre objectif. Il fonctionne aussi sur votre téléphone, sans formule à écrire.

Dans les deux cas, c\'est vous qui notez ce que vous mettez de côté. Un tableau Excel reste préférable pour choisir votre mise en page, travailler hors ligne ou exporter vos données (Akluma n\'a pas encore de fonction d\'exportation).'],
                ['Quelles devises puis-je utiliser ?', 'Akluma propose 152 devises, dont l\'euro, le franc CFA, le dollar canadien et le franc suisse. Vous choisissez la devise de chaque tirelire à sa création, et celle de votre compte est proposée par défaut. Vous pouvez donc épargner dans plusieurs devises à la fois, mais la devise d\'une tirelire ne peut plus être modifiée ensuite.

Akluma utilise des montants entiers pour certaines devises, comme le franc CFA ou le yen, et accepte jusqu\'à deux décimales pour les autres. Akluma ne fait pas de conversion entre devises : les totaux s\'affichent séparément pour chacune.'],
                ['Puis-je épargner pour plusieurs projets à la fois ?', 'Oui. Chaque projet a sa propre tirelire, et vous pouvez avoir jusqu\'à 10 tirelires actives ou en pause au total. Les tirelires terminées ou annulées ne comptent pas dans cette limite, pas plus que les brouillons.

Pour suivre plusieurs projets ensemble, regroupez leurs tirelires dans un coffre-fort : il affiche leur total pour chaque devise, sans contenir d\'argent. Votre tableau de bord affiche aussi vos objectifs et votre épargne pour chaque devise.'],
                ['Faut-il créer un compte pour essayer Akluma ?', 'Non : sans compte, vous pouvez préparer une tirelire du début à la fin et voir tout le calendrier d\'épargne d\'un plan. Pour enregistrer la tirelire et recevoir des rappels, il faut un compte gratuit, qui permet aussi de retrouver vos tirelires sur tous vos appareils. Vous pouvez créer ce compte avec un code envoyé par e-mail, avec Google ou avec un mot de passe.

Votre plan reste dans le même navigateur pendant votre inscription. Quand votre plan est prêt, vous pouvez aussi l\'enregistrer comme brouillon en indiquant uniquement votre adresse e-mail.'],
                ['Où sont stockées mes données ?', 'Akluma et vos données sont hébergés à Paris, en France. Les images envoyées dans la discussion font exception : leur service de stockage peut en conserver des copies dans plusieurs régions. Akluma ne voit jamais vos coordonnées bancaires ni votre numéro de carte, et je ne vends jamais vos données.

Un outil de statistiques respectueux de la vie privée, qui ne dépose aucun cookie, compte les visiteurs non connectés et enregistre chaque nouvelle inscription une seule fois. La politique de confidentialité détaille les données stockées, les services externes utilisés et vos droits, notamment ceux prévus par le RGPD.'],
                ['Puis-je recevoir les rappels après ma paie ? À quelle heure arrivent-ils ?', 'Oui : avec un plan hebdomadaire ou mensuel, vous choisissez le jour des rappels, par exemple le lendemain de votre paie, et pouvez le modifier tant que le plan est actif. Les e-mails arrivent à 9 h, heure locale, à chaque échéance. Les rappels ne peuvent pas être programmés toutes les deux semaines ni deux fois par mois.

Avec une tirelire classique, le rappel est facultatif : vous pouvez le recevoir chaque semaine ou chaque mois, le jour de votre choix, à 9 h également. Si les e-mails arrivent à la mauvaise heure, écrivez-moi dans la discussion et je corrigerai le fuseau horaire enregistré à votre inscription.'],
                ['Comment arrêter les e-mails de rappel ?', 'Pour arrêter tous les rappels, ouvrez votre page Profil, allez dans Préférences de notification et décochez la case des notifications par e-mail. Le changement est enregistré tout de suite.

Pour arrêter les rappels d\'un seul plan, mettez-le en pause : ils restent suspendus jusqu\'à sa reprise. Vous pouvez aussi annuler le plan, mais cette annulation est définitive. Pour une tirelire classique, ouvrez Réglages de la tirelire, cliquez sur Modifier et désactivez l\'option Rappel d\'épargne.'],
                ['Que se passe-t-il si je manque une échéance ?', 'Rien n\'est perdu : l\'échéance manquée reste dans votre calendrier, et le plan apparaît dans l\'encadré Versements en retard du tableau de bord. Vous pouvez la cocher plus tard, avec le montant réellement mis de côté.

S\'il reste une échéance à venir, vous pouvez aussi sauter celle-ci : Akluma répartit son montant sur les échéances à venir, sans changer votre objectif ni la date de fin. Vous ne pouvez pas revenir sur ce choix. Pour une interruption plus longue, mettez le plan en pause : à la reprise, Akluma reprogramme les échéances manquées et les suivantes à de nouvelles dates.'],
                ['J\'ai saisi un mauvais montant : comment le corriger ?', 'Vous ne pouvez ni modifier ni supprimer un montant enregistré, mais vous pouvez corriger une erreur. Pour un plan, décochez l\'échéance marquée par erreur, puis cochez-la à nouveau avec le bon montant si nécessaire. Si vous avez retiré trop d\'argent d\'un plan, remettez le montant retiré en trop et choisissez l\'option Argent en supplément quand Akluma vous demande à quoi sert cet argent.

Pour une tirelire classique, retirez le montant ajouté par erreur ou remettez le montant retiré par erreur. Vous pouvez faire ces corrections tant que la tirelire est active, mais un montant qui atteint l\'objectif d\'un plan termine définitivement ce plan.'],
                ['Puis-je modifier une tirelire après l\'avoir créée ?', 'Vous pouvez renommer une tirelire et modifier ses détails à tout moment. Pour un plan actif, l\'encadré Recalculer le plan d\'épargne permet de modifier le montant par échéance, ce qui peut aussi changer le nombre d\'échéances restantes et la date de fin. Vous ne pouvez pas modifier le montant de l\'objectif d\'un plan, mais vous pouvez l\'annuler et en créer un nouveau avec ce que vous avez déjà épargné comme montant de départ.

Pour une tirelire classique, vous pouvez changer ou supprimer l\'objectif tant qu\'elle est active. Vous ne pouvez pas changer la devise, le type de tirelire ni le rythme d\'un plan.'],
                ['Puis-je supprimer une tirelire ?', 'Non, mais vous pouvez l\'annuler tant qu\'elle est active ou en pause, et l\'annulation est définitive. Annuler une tirelire arrête ses rappels, libère une place dans la limite de 10 tirelires et la retire de son coffre-fort. Elle reste dans votre liste avec son historique, marquée comme annulée.

Pour interrompre un plan quelque temps, mettez-le plutôt en pause. Quand une tirelire classique ne vous sert plus, vous pouvez la marquer comme terminée ou la vider.'],
                ['Comment supprimer mon compte et mes données ?', 'Ouvrez votre page Profil et cliquez sur Supprimer le compte, en bas de la page. Pour confirmer, saisissez votre mot de passe ou tapez DELETE si votre compte n\'a pas de mot de passe. Votre compte et tout ce qu\'il contient sont supprimés aussitôt. Les copies restantes dans les sauvegardes et les journaux d\'e-mails sont supprimées dans les 45 jours.

Il n\'y a pas encore de bouton d\'exportation : si vous voulez une copie de vos données, écrivez-moi à contact@akluma.com avant de supprimer votre compte.'],
                ['Puis-je partager une tirelire avec un proche ?', 'Pas encore. Pour l\'instant, chaque tirelire appartient à un seul compte. Je prévois d\'ajouter des tirelires partagées où plusieurs personnes pourront épargner pour le même objectif. En attendant, chacun peut utiliser sa propre tirelire pour sa part de l\'objectif.'],
            ],
            'tr' => [
                ['Akluma paramı tutuyor mu? Param nerede duruyor?', 'Hayır, Akluma paranı tutmaz ve bankana bağlanmaz. Paran olduğu yerde kalır: banka hesabında, birikim hesabında ya da evde nakit olarak.

Akluma\'daki kumbaran bir banka hesabı değil, kenara koyduğun paranın kaydı. Akluma parana erişemediği için onu donduramaz, bloke edemez, hesabından ya da kartından para çekemez. Paranı ne zaman kullanacağına Akluma karışmaz.'],
                ['Akluma\'yı ücretsiz kullanabilir miyim? Reklam görür müyüm?', 'Evet, Akluma şu an ücretsiz. Kayıt olmak için kart bilgisi gerekmez. Reklam da yok.

Bu durum bir gün değişecek olursa sana önceden e-postayla haber veririm.'],
                ['Akluma\'dan faiz alabilir ya da para kazanabilir miyim?', 'Hayır. Akluma paranı tutmadığı için faiz vermez ve sana para ödemez. Akluma\'da anket doldurarak ya da reklam izleyerek de para kazanamazsın.

Akluma\'nın işi, kenara koyduğun paranın kaydını tutmak ve hedefini takip etmeni kolaylaştırmak.'],
                ['Akluma ne kadar biriktirmem gerektiğini nasıl hesaplıyor?', 'Planlı kumbarada hedef tutarını ve hedef tarihini girdiğinde Akluma her seferinde ne kadar biriktirmen gerektiğini hesaplar. Tutar yukarı yuvarlandığı için planın toplamı girdiğin hedefi biraz aşabilir. İstersen her seferinde ne kadar ayırabileceğini girip hedefe ulaşacağın tarihi öğrenebilirsin.

Bu hedef için önceden biriktirdiğin parayı da girersen Akluma yalnızca kalan tutarı planlar. Hesaplamada faiz ya da enflasyon dikkate alınmaz.'],
                ['Planlı kumbara mı, klasik kumbara mı seçmeliyim?', 'Planlı kumbarada bir hedef belirler, sonra ya bir tarih seçer ya da her seferinde ne kadar biriktireceğini girersin. Akluma bir birikim takvimi oluşturur, her birikim gününde e-posta gönderir ve hedefe ne zaman ulaşacağını gösterir. Klasik kumbarada takvim yok: istediğin zaman para ekleyebilir ya da çekebilirsin, hedef ve hatırlatma isteğe bağlı.

Kumbaranın türünü oluştururken seçersin ve sonradan değiştiremezsin ama iki türü aynı anda kullanabilirsin. Klasik kumbarayı duraklatamazsın; "Tamamlanmış" olarak işaretleyene, boşaltana ya da iptal edene kadar açık kalır.'],
                ['Dolar, euro ya da altın biriktirebilir miyim?', 'Dolar ve euro biriktirebilirsin, altın biriktiremezsin. Dolar ve euro da diğer para birimleri gibi seçilir: para birimini kumbaranı oluştururken belirlersin ve sonradan değiştiremezsin. Altın listede yok çünkü Akluma yalnızca resmî para birimleriyle çalışır.

Listedeki ZWG ise adına rağmen altın değil, Zimbabve\'nin para birimi. Akluma para birimleri arasında dönüşüm yapmaz; bu yüzden TL karşılığını ya da altın fiyatını göstermez ve her para biriminin toplamını ayrı tutar.'],
                ['Fiyatlar artarsa hedef tutarımı değiştirebilir miyim?', 'Klasik kumbarada evet: kumbara aktif olduğu sürece hedef tutarını artırabilir, azaltabilir ya da kaldırabilirsin. Planlı kumbaranın hedef tutarını ise değiştiremezsin. Daha yüksek bir hedef gerekiyorsa kumbarayı iptal edip yeni bir kumbara açabilir, o ana kadar biriktirdiğini yeni kumbaraya başlangıç tutarı olarak girebilirsin.

Akluma tutarları enflasyona göre kendiliğinden güncellemez. Her kumbarayı oluştururken seçtiğin para biriminde takip edersin.'],
                ['En fazla kaç kumbara açabilirim?', 'Aynı anda en fazla 10 aktif ya da duraklatılmış kumbaran olabilir. Tamamlanan ve iptal edilen kumbaralarla taslaklar bu sınırın dışında kalır.

Her hedef için ayrı bir kumbara açabilir, birden fazla kumbarayı bir kasada toplayabilirsin. Kasa da para tutmaz: yalnızca içindeki kumbaraların toplamını her para birimi için ayrı gösterir.'],
                ['Kayıt olmadan kullanabilir miyim?', 'Denemek için kayıt olman gerekmez: bir kumbarayı baştan sona hazırlayabilir, planlı kumbaranın tüm birikim takvimini görebilirsin. Kumbaranı kaydetmek ve hatırlatma almak için ücretsiz bir hesap gerekir. Hesabını e-postana gelen bir kodla, Google ile ya da şifreyle oluşturabilirsin.

Kayıt olurken planın aynı tarayıcıda seni bekler. Planın hazırsa onu yalnızca e-posta adresini vererek taslak olarak da kaydedebilirsin.'],
                ['Telefonumu değiştirirsem kayıtlarım kaybolur mu?', 'Hayır, kumbaraların telefonunda değil hesabında saklandığı için hiçbir şey kaybolmaz. Yeni telefonda hesabına giriş yapman yeterli. Akluma\'yı telefonda da bilgisayarda da aynı hesapla, herhangi bir tarayıcıdan kullanabilirsin; internet bağlantısı gerekir.

Android kullanıyorsan Akluma uygulamasını Google Play\'den de indirebilirsin. iPhone uygulaması yok ama iPhone\'da Akluma\'yı Safari\'den kullanabilirsin.'],
                ['Hatırlatma e-postalarını ne zaman alırım? Gününü seçebilir miyim?', 'Planlı kumbarada her birikim gününde yerel saatle sabah 9\'da bir e-posta alırsın. Haftalık ya da aylık planlarda hatırlatma günü olarak örneğin maaş gününün ertesini seçebilir, plan aktifken bu günü değiştirebilirsin. Hatırlatma seni birikim yapmaya teşvik eder ama Akluma paranı tutmadığı için hedefe ulaşana kadar paranı kilitleyemez.

Klasik kumbaraya da istersen seçtiğin günde ve aynı saatte gelen haftalık ya da aylık bir hatırlatma ekleyebilirsin. E-postalar yanlış saatte geliyorsa sohbetten bana yaz; kayıt olurken belirlenen saat dilimini düzelteyim.'],
                ['Hatırlatma e-postalarını nasıl kapatırım?', 'Tüm hatırlatmaları kapatmak için Profilim sayfasını aç ve Bildirim Tercihleri bölümündeki e-posta seçeneğinin işaretini kaldır. Değişiklik hemen kaydedilir.

Tek bir planın hatırlatmalarını durdurmak için Statü Değiştir menüsünden Beklemede seçeneğini seçerek kumbarayı duraklat; sen devam ettirene kadar hatırlatma gelmez. Kumbarayı iptal de edebilirsin ama iptal işlemi geri alınamaz. Klasik kumbaranın hatırlatmasını Kumbara ayarları bölümünden kapat.'],
                ['Bir birikim gününü kaçırırsam ne olur?', 'Kaçırdığın birikim takvimde kalır ve planın Panelim\'deki "Vadesi geçen birikimler" bölümünde görünür. Bu birikimi sonradan, ayırabildiğin tutarla kaydedebilirsin.

Sonrasında henüz günü gelmemiş bir birikim varsa kaçırdığın birikimi atlayabilirsin: Akluma bu tutarı sonraki birikimlere dağıtır, hedefin ve hedef tarihin aynı kalır. Atlamayı sonradan geri alamazsın. Uzun bir ara vereceksen planı duraklat; devam ettirdiğinde Akluma kaçırdığın birikimleri ve sonrakileri yeni tarihlere taşır.'],
                ['Yanlış tutar girdim. Nasıl düzeltirim?', 'Bir kaydı değiştiremez ya da silemezsin ama hatayı düzeltebilirsin. Planlı kumbarada yanlışlıkla işaretlediğin birikimin işaretini kaldır, gerekirse doğru tutarla yeniden kaydet. Planlı kumbaradan fazladan para çektiysen geri ekle ve Akluma bu paranın ne için olduğunu sorduğunda "Ekstra para" seçeneğini işaretle.

Klasik kumbarada yanlışlıkla eklediğin tutarı çek, yanlışlıkla çektiğin tutarı geri ekle. Bu düzeltmeleri yalnızca kumbara aktifken yapabilirsin; hedefe ulaştıran bir kayıt planı tamamlar ve bu işlem geri alınamaz.'],
                ['Kumbaramı ya da hesabımı nasıl silerim?', 'Kumbarayı silemezsin ama aktif ya da duraklatılmış bir kumbarayı iptal edebilirsin; iptal işlemi geri alınamaz. İptal edilen kumbaranın hatırlatmaları durur, 10 kumbaralık sınırda yer açılır ve kumbara listende geçmişiyle birlikte kalır.

Hesabını silmek için Profilim sayfasının en altındaki Hesabımı Sil düğmesine bas; onaylamak için şifren varsa şifreni gir, yoksa DELETE yaz. Hesabın ve içindeki her şey hemen silinir; yedeklerde ve e-posta kayıtlarında kalan kopyalar da 45 gün içinde temizlenir. Verilerinin bir kopyasını istiyorsan hesabını silmeden önce contact@akluma.com adresine yaz.'],
                ['Biriyle birlikte biriktirebilir miyim?', 'Henüz değil. Şimdilik her kumbara tek bir hesaba ait. Birkaç kişinin aynı hedef için birlikte biriktirebileceği ortak kumbaralar eklemeyi planlıyorum. O zamana kadar herkes kendi payı için ayrı bir kumbara açabilir.'],
            ],
        ];
    }
};
