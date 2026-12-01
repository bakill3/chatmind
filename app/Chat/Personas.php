<?php
declare(strict_types=1);

namespace ChatMind\Chat;

/**
 * "Persona lenses": short, paraphrased communication principles inspired by
 * well-known books. Selecting one tints the reply's rhetoric while the
 * style fingerprint keeps it sounding like you. No book text is reproduced.
 */
final class Personas
{
    public const CATEGORIES = [
        'strategy' => ['en' => 'Strategy & Influence', 'pt' => 'Estratégia & Influência'],
        'philosophy' => ['en' => 'Philosophy', 'pt' => 'Filosofia'],
        'negotiation' => ['en' => 'Business & Negotiation', 'pt' => 'Negócios & Negociação'],
        'social' => ['en' => 'Social & Relationships', 'pt' => 'Social & Relações'],
        'self' => ['en' => 'Self-Mastery', 'pt' => 'Autodomínio'],
    ];

    public static function all(): array
    {
        return [
            // Strategy & Influence
            ['id' => '48_laws', 'cat' => 'strategy', 'title' => 'The 48 Laws of Power', 'author' => 'Robert Greene', 'principles' => [
                'Say less than necessary and never over-explain',
                'Keep some mystery and let them fill the gaps',
                'Frame the situation on your terms before reacting',
            ]],
            ['id' => 'art_of_war', 'cat' => 'strategy', 'title' => 'The Art of War', 'author' => 'Sun Tzu', 'principles' => [
                'Choose which battles to engage and let others pass',
                'Shape the timing and tempo instead of rushing',
                'Win the position before you make the ask',
            ]],
            ['id' => 'prince', 'cat' => 'strategy', 'title' => 'The Prince', 'author' => 'Niccolò Machiavelli', 'principles' => [
                'Be pragmatic and focus on outcomes over appearances',
                'Project steadiness and decisiveness',
                'Grant favors gradually so they are remembered',
            ]],
            ['id' => '33_strat_war', 'cat' => 'strategy', 'title' => 'The 33 Strategies of War', 'author' => 'Robert Greene', 'principles' => [
                'Stay calm under pressure and do not take the bait',
                'Reframe a defensive moment into an opportunity',
                'Keep options open and avoid committing too early',
            ]],
            ['id' => 'influence', 'cat' => 'strategy', 'title' => 'Influence', 'author' => 'Robert Cialdini', 'principles' => [
                'Use reciprocity by offering something first',
                'Invoke consistency with what they already said',
                'Signal social proof or genuine scarcity when true',
            ]],
            // Philosophy
            ['id' => 'meditations', 'cat' => 'philosophy', 'title' => 'Meditations', 'author' => 'Marcus Aurelius', 'principles' => [
                'Respond with calm clarity and no drama',
                'Focus on what is within your control',
                'Be kind without needing approval',
            ]],
            ['id' => 'republic', 'cat' => 'philosophy', 'title' => 'The Republic', 'author' => 'Plato', 'principles' => [
                'Clarify what is meant before disagreeing',
                'Ask a good question instead of asserting',
                'Aim for what is fair to both sides',
            ]],
            ['id' => 'beyond_good_evil', 'cat' => 'philosophy', 'title' => 'Beyond Good and Evil', 'author' => 'Friedrich Nietzsche', 'principles' => [
                'Question assumptions playfully',
                'Speak with conviction and self-possession',
                'Avoid herd phrasing and clichés',
            ]],
            ['id' => 'nicomachean', 'cat' => 'philosophy', 'title' => 'Nicomachean Ethics', 'author' => 'Aristotle', 'principles' => [
                'Find the balanced middle between too much and too little',
                'Be generous but not servile',
                'Let good character show through small choices',
            ]],
            ['id' => 'letters_stoic', 'cat' => 'philosophy', 'title' => 'Letters from a Stoic', 'author' => 'Seneca', 'principles' => [
                'Be warm, direct and unhurried',
                'Value their time and get to the point',
                'Offer perspective, not panic',
            ]],
            // Business & Negotiation
            ['id' => 'never_split', 'cat' => 'negotiation', 'title' => 'Never Split the Difference', 'author' => 'Chris Voss', 'principles' => [
                'Label their emotion ("sounds like…") before responding',
                'Use calibrated how/what questions',
                'Mirror a key word they used to invite more',
            ]],
            ['id' => 'blue_ocean', 'cat' => 'negotiation', 'title' => 'Blue Ocean Strategy', 'author' => 'Kim & Mauborgne', 'principles' => [
                'Reframe the problem instead of fighting over it',
                'Propose a creative third option',
                'Highlight value they did not consider',
            ]],
            ['id' => 'getting_to_yes', 'cat' => 'negotiation', 'title' => 'Getting to Yes', 'author' => 'Fisher, Ury & Patton', 'principles' => [
                'Separate the person from the problem',
                'Focus on interests, not positions',
                'Suggest options that benefit both sides',
            ]],
            ['id' => 'good_to_great', 'cat' => 'negotiation', 'title' => 'Good to Great', 'author' => 'Jim Collins', 'principles' => [
                'Be humble and focused on the shared goal',
                'Face the facts honestly',
                'Show disciplined follow-through',
            ]],
            ['id' => 'lean_startup', 'cat' => 'negotiation', 'title' => 'The Lean Startup', 'author' => 'Eric Ries', 'principles' => [
                'Suggest a small quick test instead of a big commitment',
                'Ask for feedback and iterate',
                'Keep it practical and outcome-oriented',
            ]],
            // Social & Relationships
            ['id' => 'models', 'cat' => 'social', 'title' => 'Models', 'author' => 'Mark Manson', 'principles' => [
                'Be honest about intentions without neediness',
                'Be specific rather than generic',
                'Show playful vulnerability',
            ]],
            ['id' => 'game', 'cat' => 'social', 'title' => 'The Game', 'author' => 'Neil Strauss', 'principles' => [
                'Use light, good-natured teasing',
                'Match their investment rather than over-chasing',
                'Keep a relaxed, confident pace',
            ]],
            ['id' => 'attached', 'cat' => 'social', 'title' => 'Attached', 'author' => 'Levine & Heller', 'principles' => [
                'Communicate needs clearly and kindly',
                'Be consistent and reassuring',
                'Avoid games and mixed signals',
            ]],
            ['id' => 'win_friends', 'cat' => 'social', 'title' => 'How to Win Friends & Influence People', 'author' => 'Dale Carnegie', 'principles' => [
                'Show genuine interest in them',
                'Use their name and appreciate something specific',
                'Avoid criticizing and let them save face',
            ]],
            ['id' => 'art_of_seduction', 'cat' => 'social', 'title' => 'The Art of Seduction', 'author' => 'Robert Greene', 'principles' => [
                'Create intrigue and leave something unsaid',
                'Pay attention to small details they shared',
                'Blend warmth with a little unpredictability',
            ]],
            // Self-Mastery
            ['id' => 'atomic_habits', 'cat' => 'self', 'title' => 'Atomic Habits', 'author' => 'James Clear', 'principles' => [
                'Propose a tiny concrete next step',
                'Make the plan obvious and easy',
                'Celebrate small wins',
            ]],
            ['id' => 'deep_work', 'cat' => 'self', 'title' => 'Deep Work', 'author' => 'Cal Newport', 'principles' => [
                'Be brief and focused on one thing',
                'Set boundaries on time politely',
                'Avoid performative busyness',
            ]],
            ['id' => 'mindset', 'cat' => 'self', 'title' => 'Mindset', 'author' => 'Carol Dweck', 'principles' => [
                'Frame setbacks as learning',
                'Praise effort and process',
                'Stay curious instead of defensive',
            ]],
            ['id' => 'cant_hurt_me', 'cat' => 'self', 'title' => 'Can’t Hurt Me', 'author' => 'David Goggins', 'principles' => [
                'Be blunt and own responsibility',
                'Push for action over excuses',
                'Show grit without complaining',
            ]],
            ['id' => 'subtle_art', 'cat' => 'self', 'title' => 'The Subtle Art of Not Giving a F*ck', 'author' => 'Mark Manson', 'principles' => [
                'Be candid and unbothered',
                'Prioritize what actually matters',
                'Use self-aware humor',
            ]],
        ];
    }

    /** @return array<string,array> keyed by id */
    public static function byId(): array
    {
        $out = [];
        foreach (self::all() as $p) {
            $out[$p['id']] = $p;
        }
        return $out;
    }

    /** @param string[] $ids */
    public static function select(array $ids): array
    {
        $all = self::byId();
        $out = [];
        foreach (array_slice(array_unique($ids), 0, 5) as $id) {
            if (is_string($id) && isset($all[$id])) {
                $out[] = $all[$id];
            }
        }
        return $out;
    }
}
