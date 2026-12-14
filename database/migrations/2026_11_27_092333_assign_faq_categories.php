<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Gives each of the 56 FAQs shipped by 2026_10_23_111112_insert_initial_faqs its topic
     * group (#913, Decision 4), matched by locale and question. sort_order becomes the
     * position within the group, in the order listed here. A row whose question was edited
     * in the admin does not match: it keeps a null category and its sort_order, and the
     * page shows it after the groups until the admin sets its group.
     */
    public function up(): void
    {
        foreach ($this->groups() as $locale => $groups) {
            foreach ($groups as $category => $questions) {
                foreach ($questions as $index => $question) {
                    DB::table('faqs')
                        ->where('locale', $locale)
                        ->where('question', $question)
                        ->update(['category' => $category, 'sort_order' => $index + 1]);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     *
     * Clears every group and numbers each locale 1..n again in id order, which is the
     * order the content migration inserted the rows in.
     */
    public function down(): void
    {
        DB::table('faqs')->update(['category' => null]);

        foreach (DB::table('faqs')->distinct()->pluck('locale') as $locale) {
            $ids = DB::table('faqs')->where('locale', $locale)->orderBy('id')->pluck('id');

            foreach ($ids as $index => $id) {
                DB::table('faqs')->where('id', $id)->update(['sort_order' => $index + 1]);
            }
        }
    }

    /**
     * The questions of each group, per locale, exactly as the content migration stored them.
     *
     * @return array<string, array<string, list<string>>>
     */
    private function groups(): array
    {
        return [
            'en' => [
                'about' => [
                    'Is Akluma a savings tracker or a budget app?',
                    'Is Akluma free? Are there ads?',
                    'Do I have to connect my bank account?',
                    'Does Akluma hold my money or pay interest?',
                    'Why use Akluma instead of a spreadsheet?',
                    'Can I use Akluma on my phone and other devices?',
                    'Can I try it without an account?',
                ],
                'plans' => [
                    'How does Akluma work out how much to save?',
                    "What's the difference between a plan and a classic piggy bank?",
                    'Which currencies can I use?',
                    'Can I save for several goals at once? Is there a limit?',
                    'Can I use Akluma for sinking funds?',
                ],
                'reminders' => [
                    'When do reminder emails arrive, and can I pick the day?',
                    'How do I stop reminder emails?',
                    'What if I miss a saving day?',
                ],
                'account' => [
                    'I entered the wrong amount. How do I fix it?',
                    'Can I change a piggy bank after creating it?',
                    'Can I delete a piggy bank?',
                    'What happens when I reach my goal?',
                    'Can I share a piggy bank with my partner?',
                    'Is my data safe, and can I delete it?',
                ],
            ],
            'fr' => [
                'about' => [
                    'Akluma est-il gratuit ? Y a-t-il de la publicité ?',
                    'Dois-je connecter mon compte bancaire ?',
                    'Akluma garde-t-il mon argent ou me verse-t-il des intérêts ?',
                    'Akluma suit-il mes dépenses ?',
                    "Pourquoi un suivi d'épargne en ligne plutôt qu'un tableau Excel ?",
                    'Faut-il créer un compte pour essayer Akluma ?',
                ],
                'plans' => [
                    'Comment savoir combien épargner chaque mois avec Akluma ?',
                    "Plan d'épargne ou tirelire classique : quelle différence ?",
                    'Quelles devises puis-je utiliser ?',
                    'Puis-je épargner pour plusieurs projets à la fois ?',
                ],
                'reminders' => [
                    'Puis-je recevoir les rappels après ma paie ? À quelle heure arrivent-ils ?',
                    'Comment arrêter les e-mails de rappel ?',
                    'Que se passe-t-il si je manque une échéance ?',
                ],
                'account' => [
                    "J'ai saisi un mauvais montant : comment le corriger ?",
                    "Puis-je modifier une tirelire après l'avoir créée ?",
                    'Puis-je supprimer une tirelire ?',
                    'Puis-je partager une tirelire avec un proche ?',
                    'Où sont stockées mes données ?',
                    'Comment supprimer mon compte et mes données ?',
                ],
            ],
            'tr' => [
                'about' => [
                    'Akluma paramı tutuyor mu? Param nerede duruyor?',
                    "Akluma'yı ücretsiz kullanabilir miyim? Reklam görür müyüm?",
                    "Akluma'dan faiz alabilir ya da para kazanabilir miyim?",
                    'Kayıt olmadan kullanabilir miyim?',
                    'Telefonumu değiştirirsem kayıtlarım kaybolur mu?',
                ],
                'plans' => [
                    'Akluma ne kadar biriktirmem gerektiğini nasıl hesaplıyor?',
                    'Planlı kumbara mı, klasik kumbara mı seçmeliyim?',
                    'Dolar, euro ya da altın biriktirebilir miyim?',
                    'En fazla kaç kumbara açabilirim?',
                ],
                'reminders' => [
                    'Hatırlatma e-postalarını ne zaman alırım? Gününü seçebilir miyim?',
                    'Hatırlatma e-postalarını nasıl kapatırım?',
                    'Bir birikim gününü kaçırırsam ne olur?',
                ],
                'account' => [
                    'Fiyatlar artarsa hedef tutarımı değiştirebilir miyim?',
                    'Yanlış tutar girdim. Nasıl düzeltirim?',
                    'Kumbaramı ya da hesabımı nasıl silerim?',
                    'Biriyle birlikte biriktirebilir miyim?',
                ],
            ],
        ];
    }
};
