#!/usr/bin/env node
/*
 * Generates the fictional demo chat used by "Load demo chat".
 *   node samples/generate-demo.js
 *
 * Everyone and everything in it is made up. Alex (the "you" of the demo)
 * writes lowercase, laughs with "haha", double-texts and rarely uses periods.
 * Sam writes in sentence case, uses exclamation marks and starts most chats.
 * Output is deterministic (seeded PRNG) so the file is stable in git.
 */
'use strict';
const fs = require('fs');
const path = require('path');

let seed = 20250301;
const rnd = () => ((seed = (seed * 1664525 + 1013904223) >>> 0) / 4294967296);
const pick = (a) => a[Math.floor(rnd() * a.length)];
const chance = (p) => rnd() < p;
const int = (a, b) => a + Math.floor(rnd() * (b - a + 1));

const A = 'Alex Morgan';
const S = 'Sam Rivera';

// Each exchange is a list of [speaker, text]. "A" lines may be bursts (arrays).
const EX = [
  [[S, 'Good morning! Did you see the email from the landlord?'], [A, ['morning', 'nope what did they say']], [S, 'They’re finally fixing the heating next week 🙌'], [A, 'about time haha']],
  [[S, 'Biscuit stole an entire croissant off the counter this morning'], [A, ['NO 😂', 'that dog has no shame']], [S, 'Zero. He looked me dead in the eye while eating it.'], [A, 'legend behavior honestly']],
  [[A, ['u free tonight?', 'thinking ramen']], [S, 'Always free for ramen! 7:30?'], [A, 'perfect see u there']],
  [[S, 'How did the pitch go??'], [A, ['honestly better than expected', 'they want a second meeting']], [S, 'That’s amazing!! I knew it would go well 😊'], [A, 'still nervous haha but yeah its good news']],
  [[S, 'Can you send me that playlist from the road trip?'], [A, ['yes one sec', 'sent']], [S, 'You’re the best!']],
  [[A, ['ok i finally tried the recipe', 'it was a disaster 😂']], [S, 'Oh no, what happened?'], [A, ['i used baking soda instead of baking powder', 'apparently thats a big deal']], [S, 'Haha it really is. Next time we cook it together!']],
  [[S, 'Reminder: my sister’s birthday dinner is on Friday!'], [A, 'got it, should i bring anything?'], [S, 'Maybe a bottle of wine? She likes reds.'], [A, 'on it 🍷']],
  [[A, ['have u watched the new episode', 'no spoilers but WOW']], [S, 'Not yet!! Don’t say anything!'], [A, 'my lips are sealed 🤐']],
  [[S, 'I think I want to start running again. Want to join?'], [A, ['define running', 'like slowly? haha']], [S, 'Slowly is perfect. Saturday 9am at the park?'], [A, 'ok fine but u owe me coffee after']],
  [[S, 'Ugh, work is so intense this week.'], [A, ['sorry 😕', 'want me to bring dinner over later?']], [S, 'That would honestly make my day.'], [A, 'say no more, thai or pizza?'], [S, 'Thai please!']],
  [[A, ['quick q', 'whats the name of that bookshop near the station']], [S, 'Paper Lantern! The one with the cat.'], [A, 'yes thats it thanks']],
  [[S, 'Look at this sunset from my balcony'], [S, '<Media omitted>'], [A, ['wow', 'ok i need to move to ur building']]],
  [[A, ['the side project is finally live', 'like actually live']], [S, 'WHAT! Send me the link!'], [A, 'its rough haha but here it is'], [S, 'This looks so good. I’m so proud of you 🙌']],
  [[S, 'Are you coming to the climbing gym on Wednesday?'], [A, ['probably', 'my arms still hurt from last time tho']], [S, 'That means it’s working!'], [A, 'thats what they all say 😂']],
  [[A, ['biscuit update pls', 'i need dog content']], [S, '<Media omitted>'], [S, 'He fell asleep in the laundry basket again.'], [A, 'im crying hes perfect']],
  [[S, 'Do you still have my blue umbrella?'], [A, ['uhh', 'maybe', 'ill check tonight haha']], [S, 'Haha no rush, it’s just supposed to rain all week.'], [A, 'ok ill check NOW']],
  [[A, ['concert tickets just dropped', 'should we go??']], [S, 'Yes!! How much are they?'], [A, 'like 45 each'], [S, 'Worth it. Buy them before they sell out!'], [A, 'done ✅']],
  [[S, 'I just finished that book you recommended.'], [A, ['and??', 'did u cry at the end']], [S, 'Obviously. Why would you do this to me?'], [A, 'haha told u it was good']],
  [[A, ['running late', 'like 10 min sorry']], [S, 'No worries! I’ll grab us a table.']],
  [[S, 'Happy Friday!! Any plans for the weekend?'], [A, ['not really', 'maybe the farmers market saturday']], [S, 'Ooh can I come? I need fresh bread.'], [A, 'obviously, 10ish?']],
  [[A, ['do u know a good plumber', 'my sink is making noises']], [S, 'Marco fixed mine last year. I’ll send you his number.'], [S, 'He’s really nice and not expensive.'], [A, 'ur a lifesaver']],
  [[S, 'How are you feeling today? You seemed tired yesterday.'], [A, ['better thanks', 'just needed sleep haha']], [S, 'Good! Take it easy this weekend.']],
  [[A, ['ok random but', 'pineapple on pizza yes or no']], [S, 'Absolutely yes and I will not be taking questions.'], [A, 'respect 😂']],
  [[S, 'The bakery on 5th has cinnamon rolls again!'], [A, ['stop', 'im on my way']], [S, 'Get me one too!']],
  [[A, ['my mom says hi btw', 'she still talks about ur lasagna']], [S, 'Aww tell her I said hi! I’ll make it again for her visit.'], [A, 'she will literally cry haha']],
  [[S, 'Did you end up applying for that job?'], [A, ['yeah sent it yesterday', 'fingers crossed']], [S, 'You’ve got this! They’d be lucky to have you.']],
  [[A, ['lunch tomorrow?', 'i found a new taco place']], [S, 'Yes! 12:30 works for me.'], [A, 'deal']],
  [[S, 'I accidentally joined a book club with 14 retirees.'], [A, ['how do u accidentally join a book club', '😂😂']], [S, 'I went to ask about a flyer and now I’m the secretary.'], [A, 'this is the best thing ive heard all week']],
  [[A, ['gym was brutal today', 'cant feel my legs']], [S, 'Leg day? Respect. Stretch tonight!'], [A, 'yes coach']],
  [[S, 'Thank you again for helping me move the couch.'], [A, ['anytime', 'my back says otherwise but anytime haha']], [S, 'Dinner is on me this weekend!']],
  [[A, ['ok i need advice', 'should i dye my hair']], [S, 'What color are you thinking?'], [A, 'blue? lol'], [S, 'Honestly? Do it. Life is short!']],
  [[S, 'It’s snowing!!! ❄️'], [A, ['wait really', 'its just rain here 😭']], [S, 'Come over, we can build a tiny snowman.']],
  [[A, ['have u tried the new coffee place', 'the oat latte is unreal']], [S, 'Not yet! Is it the one by the library?'], [A, 'yes go tomorrow trust me']],
  [[S, 'Can we move dinner to 8? Running behind at work.'], [A, 'sure no problem'], [S, 'Thank you!! See you then.']],
  [[A, ['just saw a dog that looks exactly like biscuit', 'i almost kidnapped him']], [S, 'Haha please don’t get arrested!'], [A, 'no promises']],
  [[S, 'Big news: I got the promotion!!'], [A, ['WHAT', 'congrats!!! 🎉', 'we are celebrating this weekend no excuses']], [S, 'Thank you!! I still can’t believe it.'], [A, 'i can, ur amazing']],
  [[A, ['whats the wifi password at ur place again', 'my phone forgot it']], [S, 'BiscuitIsAGoodBoy, all one word!'], [A, 'of course it is haha']],
  [[S, 'Want to try that pottery class next month?'], [A, ['yes', 'i will be terrible but yes']], [S, 'That’s the spirit! I’ll book us two spots.']],
  [[A, ['cant sleep', 'u up?']], [S, 'Yeah, can’t sleep either. Everything ok?'], [A, ['yeah just thinking too much', 'about the job stuff']], [S, 'Want to talk tomorrow over breakfast? My treat.'], [A, 'that would be nice, thanks']],
  [[S, 'Biscuit has a vet appointment Thursday, can you come with me? He hates the car.'], [A, ['of course', 'ill bring treats for bribery']], [S, 'You’re his favorite person, you know that?']],
  [[A, ['the museum has free entry sunday', 'wanna go?']], [S, 'Yes! Let’s get brunch first.'], [A, 'perfect plan']],
  [[S, 'Did you finish the puzzle?'], [A, ['NO', 'one piece is missing and its killing me']], [S, 'Check under the couch. It’s always under the couch.'], [A, 'found it 😂 how did u know']],
  [[A, ['quick favor', 'can u water my plants while im away']], [S, 'Of course! When do you leave?'], [A, 'thursday, back monday'], [S, 'Got it. Leave the key under the mat!']],
  [[S, 'I miss our road trip. We need another one soon!'], [A, ['same', 'coast this time?']], [S, 'Yes!! Let’s plan it next weekend.']],
  [[A, ['ok i made a spreadsheet', 'for the trip budget haha']], [S, 'Of course you did. Send it over!'], [A, 'sent, dont judge the color coding']],
  [[S, 'What do you want for your birthday?'], [A, ['nothing!!', 'honestly just dinner with u guys']], [S, 'Too bad, I already bought you something.'], [A, 'sam 😭']],
];

const ARC = [
  // The final, scripted days (these are what the screenshots show).
  [[S, 'Are we still on for Saturday? 🏔️'], [A, ['yesss obviously', 'what time r u thinking']], [S, '7am? Want to beat the crowds at the trailhead!']],
];

const lines = [];
const fmt = (d) => {
  const p = (n) => String(n).padStart(2, '0');
  return `${p(d.getDate())}/${p(d.getMonth() + 1)}/${d.getFullYear()}, ${p(d.getHours())}:${p(d.getMinutes())}`;
};
const push = (d, who, text) => lines.push(`${fmt(d)} - ${who}: ${text}`);

function play(ex, start) {
  let t = new Date(start);
  let prev = null;
  for (const [who, text] of ex) {
    const parts = Array.isArray(text) ? text : [text];
    if (prev !== null) {
      // Reply delay: Alex is fast, Sam takes a bit longer.
      const mins = who === A ? int(1, chance(0.15) ? 25 : 6) : int(2, chance(0.2) ? 45 : 14);
      t = new Date(t.getTime() + mins * 60000);
    }
    parts.forEach((part, i) => {
      if (i > 0) t = new Date(t.getTime() + int(10, 50) * 1000);
      push(t, who, part);
    });
    prev = who;
  }
  return t;
}

lines.push('01/03/2025, 09:12 - Messages and calls are end-to-end encrypted. Only people in this chat can read, listen to, or share them.');
const startDay = new Date(2025, 2, 1);
const endDay = new Date(2025, 9, 24);
let used = 0;
for (let d = new Date(startDay); d <= endDay; d.setDate(d.getDate() + 1)) {
  const weekend = d.getDay() === 0 || d.getDay() === 6;
  if (!chance(weekend ? 0.75 : 0.62)) continue;
  const sessions = chance(0.35) ? 2 : 1;
  let last = null;
  for (let s = 0; s < sessions; s++) {
    const ex = EX[(used++ * 7 + int(0, 3)) % EX.length];
    const morning = ex[0][0] === S && chance(0.55);
    const hour = morning ? int(7, 10) : (chance(0.7) ? int(18, 23) : int(12, 17));
    const start = new Date(d.getFullYear(), d.getMonth(), d.getDate(), hour, int(0, 59));
    if (last && start <= last) start.setTime(last.getTime() + int(40, 180) * 60000);
    if (start.getDate() !== d.getDate()) break;
    last = play(ex, start);
    if (chance(0.06)) { last = new Date(last.getTime() + 60000); push(last, pick([A, S]), pick(['<Media omitted>', '<Media omitted>', 'This message was deleted'])); }
  }
}
// Final scripted exchange on the last day.
play(ARC[0], new Date(2025, 9, 25, 19, 42));

const out = path.join(__dirname, 'WhatsApp Chat with Sam Rivera.txt');
fs.writeFileSync(out, lines.join('\n') + '\n');
console.log(`Wrote ${lines.length} lines to ${out}`);
