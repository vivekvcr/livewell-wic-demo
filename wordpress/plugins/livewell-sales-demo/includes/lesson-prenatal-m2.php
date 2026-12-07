<?php
/**
 * Example lesson: AZ WIC Prenatal Nutrition, Module 2 — Healthy Eating and Supplements.
 *
 * Source: ADHS-Prenatal-Nutrition-v14.story (Articulate Storyline 360), slides 6–14, supplied
 * by BrushArt. Every fact, number and quiz answer below comes from that module's on-slide
 * text and narration; the original narration recordings are reused. What is new is the
 * instructional design: each slide is now something to do (explore the plate, call myth or
 * fact, sort foods, compare amounts, practise a conversation) rather than text to read.
 *
 * The two practice-conversation slides and the takeaways are new teaching material built
 * only from facts in this module, and are marked as such in the review notes.
 *
 * Returns the course definition used by LWSD_Lesson::seed().
 */

defined( 'ABSPATH' ) || exit;

$a = LWSD_URL . 'assets/lesson/';

return array(
	'title'   => 'Prenatal Nutrition: Healthy Eating and Supplements',
	'excerpt' => 'How MyPlate guidance changes in pregnancy, why prenatal vitamins matter (and why more is not better), folic acid and iron, iron deficiency anemia, and the extra needs of pregnant teens.',
	'cover'   => $a . 'intro-eating.jpg',
	'credit'  => 'Nutrition',
	'module'  => 'Module 2 · Healthy Eating and Supplements',
	'slides'  => array(

		/* 1 ------------------------------------------------------------ */
		array(
			'key'     => 'intro',
			'title'   => 'Healthy Eating and Supplements',
			'audio'   => $a . '01-intro.mp3',
			'seconds' => 7,
			'script'  => 'Welcome to Module 2. In this module, we\'ll focus on healthy eating and supplements during pregnancy.',
			'html'    => '<p>Welcome to Module 2. In this module we focus on healthy eating and supplements during pregnancy.</p><ul><li>How MyPlate guidance changes in pregnancy</li><li>Why prenatal vitamins matter — and why more is not better</li><li>Folic acid and iron: how much, and why</li><li>Iron deficiency anemia</li><li>Extra needs of pregnant teens</li></ul>',
			'block'   => array(
				'type'       => 'hero',
				'image'      => $a . 'intro-eating.jpg',
				'lead'       => 'Pregnancy changes what a woman\'s body needs. In about 10 minutes you\'ll learn what to share with participants about eating well and taking supplements.',
				'objectives' => array(
					'Explain how MyPlate guidance changes in pregnancy',
					'Describe why prenatal vitamins matter — and why more is not better',
					'Give the folic acid and iron amounts pregnant women need',
					'Recognise iron deficiency anemia and how it is resolved',
					'Note the extra nutrient needs of pregnant teens',
				),
				'meta'       => array( '11 short slides', 'About 10 minutes', '2 quick checks', 'Narrated' ),
			),
		),

		/* 2 ------------------------------------------------------------ */
		array(
			'key'     => 'plate',
			'title'   => 'Healthy eating: the same plate, a little more',
			'audio'   => $a . '02-healthy-eating.mp3',
			'seconds' => 23,
			'script'  => 'The ChooseMyPlate recommendations during pregnancy are very similar to the general ChooseMyPlate recommendations. Pregnant women should consume a healthy, well-balanced diet that contains a variety of foods from all the food groups: fruits, vegetables, whole grains, protein, and dairy. They also need to consume extra calories in order to gain an appropriate amount of weight during pregnancy.',
			'html'    => '<p>The MyPlate recommendations during pregnancy are very similar to the general recommendations: a healthy, well-balanced diet with a variety of foods from all the food groups — fruits, vegetables, whole grains, protein and dairy. Pregnant women also need extra calories to gain an appropriate amount of weight.</p>',
			'block'   => array(
				'type'   => 'plate',
				'lead'   => 'MyPlate in pregnancy is very similar to the everyday plate: a well-balanced diet with a variety of foods from <strong>all five food groups</strong>. Tap each group to explore it.',
				'groups' => array(
					array( 'id' => 'fruits', 'label' => 'Fruits', 'color' => '#E4572E', 'foods' => array( 'Citrus fruits', 'Strawberries', 'Orange juice' ), 'tip' => 'Fruits high in vitamin C help the body absorb iron — you\'ll see why later in this module.' ),
					array( 'id' => 'veg', 'label' => 'Vegetables', 'color' => '#4C9F70', 'foods' => array( 'Broccoli', 'Asparagus', 'Bell peppers', 'Tomatoes', 'Green leafy vegetables' ), 'tip' => 'Broccoli and asparagus are naturally high in folate.' ),
					array( 'id' => 'grains', 'label' => 'Grains', 'color' => '#D99A2B', 'foods' => array( 'Whole-grain bread', 'Rice', 'Pasta', 'Tortillas', 'Noodles' ), 'tip' => 'Choose whole grains. Pasta, tortillas, bread, rice and noodles are sometimes fortified with folic acid.' ),
					array( 'id' => 'protein', 'label' => 'Protein', 'color' => '#895577', 'foods' => array( 'Meat', 'Eggs', 'Beans and lentils', 'Nuts and seeds' ), 'tip' => 'These are iron-containing foods — important because iron needs rise in pregnancy.' ),
					array( 'id' => 'dairy', 'label' => 'Dairy', 'color' => '#3E7CB1', 'foods' => array( 'Milk', 'Yogurt', 'Cheese' ), 'tip' => 'Dairy is one of the five food groups in a well-balanced pregnancy diet.' ),
				),
				'after'  => array( 'title' => 'And a little more', 'text' => 'Pregnant women also need to eat <strong>extra calories</strong> so they gain an appropriate amount of weight during pregnancy.' ),
			),
		),

		/* 3 ------------------------------------------------------------ */
		array(
			'key'     => 'supplements',
			'title'   => 'Prenatal vitamins: myth or fact?',
			'audio'   => $a . '03-supplements.mp3',
			'seconds' => 37,
			'script'  => 'Pregnant women also need additional nutrients, which is why prenatal vitamins are so important. Pregnant women should consume prenatal vitamins during pregnancy as directed by their doctor. Prenatal vitamins are specifically designed to meet nutrient needs during pregnancy. Some women mistakenly believe that taking additional prenatal vitamins, or taking additional specific nutrients such as vitamin A, or Vitamin D, can offer additional benefits, which is rarely true. On the other hand, taking too many vitamins can actually be toxic.',
			'html'    => '<p>Pregnant women need additional nutrients, which is why prenatal vitamins are so important. They should take prenatal vitamins as directed by their doctor; prenatal vitamins are specifically designed to meet nutrient needs during pregnancy. Taking extra prenatal vitamins, or extra vitamin A or vitamin D, rarely offers additional benefits — and too many vitamins can be toxic.</p>',
			'block'   => array(
				'type'  => 'mythfact',
				'image' => $a . 'vitamins.jpg',
				'lead'  => 'Participants hear a lot about vitamins. Decide whether each statement is a <strong>myth</strong> or a <strong>fact</strong>.',
				'cards' => array(
					array( 'text' => 'Prenatal vitamins are specially designed to meet nutrient needs during pregnancy.', 'answer' => 'fact', 'why' => 'That\'s why they are so important. Pregnant women should take them as directed by their doctor.' ),
					array( 'text' => 'Taking an extra prenatal vitamin — or extra vitamin A or D — gives the baby extra benefits.', 'answer' => 'myth', 'why' => 'Taking additional vitamins rarely offers additional benefits.' ),
					array( 'text' => 'You can\'t really take too many vitamins.', 'answer' => 'myth', 'why' => 'Taking too many vitamins can actually be toxic.' ),
				),
			),
		),

		/* 4 ------------------------------------------------------------ */
		array(
			'key'     => 'folic',
			'title'   => 'Folic acid: start before pregnancy',
			'audio'   => $a . '04-folic-acid.mp3',
			'seconds' => 47,
			'script'  => 'Folic acid is the synthetic, more absorbable version of folate. Folic acid helps prevent neural tube defects like spina bifida, which is a condition characterized by the incomplete development of a baby\'s spinal cord. It\'s especially important for women who may become pregnant to supplement 400 mcg of folic acid daily. Otherwise, neural tube defects will often occur before they even realize they\'re pregnant. Pregnant women should also supplement 600 mcg of folic acid daily, which is the amount commonly found in prenatal vitamins. Also, foods such as dried beans, asparagus, broccoli and orange juice are naturally high in folate and foods such as pasta, tortillas, bread, rice and noodles are sometimes fortified with folic acid.',
			'html'    => '<p>Folic acid is the synthetic, more absorbable version of folate. It helps prevent neural tube defects like spina bifida (incomplete development of a baby\'s spinal cord). Women who may become pregnant should supplement 400 mcg daily, because neural tube defects often occur before a woman realises she is pregnant. Pregnant women should supplement 600 mcg daily — the amount commonly found in prenatal vitamins.</p><p>Naturally high in folate: dried beans, asparagus, broccoli, orange juice. Sometimes fortified with folic acid: pasta, tortillas, bread, rice, noodles.</p>',
			'block'   => array(
				'type'    => 'sorter',
				'image'   => $a . 'folate-foods.jpg',
				'lead'    => 'Folic acid is the synthetic, more absorbable form of folate. It helps prevent <strong>neural tube defects</strong> like spina bifida — which often happen before a woman even knows she\'s pregnant.',
				'doses'   => array(
					array( 'n' => '400', 'unit' => 'mcg a day', 'who' => 'Women who may become pregnant' ),
					array( 'n' => '600', 'unit' => 'mcg a day', 'who' => 'During pregnancy — the amount commonly in prenatal vitamins' ),
				),
				'prompt'  => 'Sort the foods: is each one naturally high in folate, or sometimes fortified with folic acid?',
				'buckets' => array(
					array( 'id' => 'natural', 'label' => 'Naturally high in folate' ),
					array( 'id' => 'fortified', 'label' => 'Sometimes fortified' ),
				),
				'items'   => array(
					array( 'text' => 'Dried beans', 'bucket' => 'natural' ),
					array( 'text' => 'Pasta', 'bucket' => 'fortified' ),
					array( 'text' => 'Asparagus', 'bucket' => 'natural' ),
					array( 'text' => 'Tortillas', 'bucket' => 'fortified' ),
					array( 'text' => 'Broccoli', 'bucket' => 'natural' ),
					array( 'text' => 'Bread', 'bucket' => 'fortified' ),
					array( 'text' => 'Orange juice', 'bucket' => 'natural' ),
					array( 'text' => 'Rice', 'bucket' => 'fortified' ),
					array( 'text' => 'Noodles', 'bucket' => 'fortified' ),
				),
			),
		),

		/* 5 ------------------------------------------------------------ */
		array(
			'key'     => 'iron',
			'title'   => 'Iron: more blood, more iron',
			'audio'   => $a . '05-iron.mp3',
			'seconds' => 25,
			'script'  => 'Iron is attached to a protein in your blood called hemoglobin, which transfers oxygen throughout your body. Blood volume increases 50 percent during pregnancy. Therefore, pregnant women require 50% more iron consumption. The recommended intake for non-pregnant women is 18 mg per day, and 27 mg per day for pregnant women. Most prenatal vitamins contain 27 mg of iron.',
			'html'    => '<p>Iron is attached to hemoglobin, a protein in the blood that carries oxygen through the body. Blood volume increases 50% during pregnancy, so pregnant women need 50% more iron. Recommended intake: 18 mg a day for non-pregnant women, 27 mg a day for pregnant women. Most prenatal vitamins contain 27 mg of iron.</p>',
			'block'   => array(
				'type'  => 'stat',
				'image' => $a . 'iron-foods.jpg',
				'chain' => array(
					array( 'big' => 'Hemoglobin', 'text' => 'Iron is attached to hemoglobin, the protein in blood that carries oxygen through the body.' ),
					array( 'big' => '+50%', 'text' => 'Blood volume increases 50% during pregnancy.' ),
					array( 'big' => '+50%', 'text' => 'So pregnant women need 50% more iron.' ),
				),
				'bars'  => array(
					'title' => 'Recommended iron intake',
					'unit'  => 'mg a day',
					'max'   => 30,
					'rows'  => array(
						array( 'label' => 'Not pregnant', 'n' => 18 ),
						array( 'label' => 'Pregnant', 'n' => 27, 'hi' => true ),
					),
					'note'  => 'Most prenatal vitamins contain 27 mg of iron.',
				),
			),
		),

		/* 6 ------------------------------------------------------------ */
		array(
			'key'     => 'anemia',
			'title'   => 'Iron deficiency anemia',
			'audio'   => $a . '06-anemia.mp3',
			'seconds' => 51,
			'script'  => 'Iron deficiency anemia develops when the body\'s iron stores are too low. Without enough iron, the body isn\'t able to make adequate amounts of healthy red blood cells. Individuals with iron deficiency anemia often have symptoms such as muscle weakness, lethargy, headaches, and dizziness. Anemia developed during pregnancy is also associated with miscarriage, low birth weight, and prematurity. Iron deficiency anemia can usually be resolved by consuming iron-containing foods such as meat, eggs, nuts, seeds, beans, lentils, and green leafy vegetables, and by consuming additional iron supplements at the direction of a doctor. Consuming foods high in iron along with foods high in vitamin C, such as citrus fruits, bell peppers, strawberries, and tomatoes, also helps to increase iron absorption.',
			'html'    => '<p>Iron deficiency anemia develops when the body\'s iron stores are too low, so the body can\'t make enough healthy red blood cells.</p><p>Symptoms: muscle weakness, lethargy, headaches, dizziness. In pregnancy, anemia is associated with miscarriage, low birth weight and prematurity.</p><p>It can usually be resolved by eating iron-containing foods (meat, eggs, nuts, seeds, beans, lentils, green leafy vegetables), taking iron supplements as directed by a doctor, and eating iron foods with vitamin C foods (citrus fruits, bell peppers, strawberries, tomatoes) to increase absorption.</p>',
			'block'   => array(
				'type'  => 'tabs',
				'image' => $a . 'anemia-cells.png',
				'alt'   => 'Two magnified drops of blood: normal blood with many red blood cells, and anemic blood with far fewer.',
				'lead'  => 'It develops when the body\'s iron stores are too low — without enough iron, the body can\'t make enough healthy red blood cells.',
				'tabs'  => array(
					array( 'label' => 'Signs', 'icon' => 'clock', 'title' => 'Common symptoms', 'items' => array( 'Muscle weakness', 'Lethargy', 'Headaches', 'Dizziness' ) ),
					array( 'label' => 'Risks', 'icon' => 'overdue', 'title' => 'In pregnancy, anemia is associated with', 'items' => array( 'Miscarriage', 'Low birth weight', 'Prematurity' ) ),
					array( 'label' => 'What helps', 'icon' => 'approv', 'title' => 'It can usually be resolved by', 'items' => array( 'Eating iron-containing foods', 'Taking iron supplements as directed by a doctor', 'Eating iron foods together with vitamin C foods' ) ),
				),
				'pair'  => array(
					'title' => 'Build a better-absorbed meal',
					'text'  => 'Pick one iron food and one vitamin C food. Eaten together, vitamin C helps increase iron absorption.',
					'iron'  => array( 'Meat', 'Eggs', 'Beans', 'Lentils', 'Nuts and seeds', 'Leafy greens' ),
					'vitc'  => array( 'Citrus fruits', 'Bell peppers', 'Strawberries', 'Tomatoes' ),
				),
			),
		),

		/* 7 ------------------------------------------------------------ */
		array(
			'key'     => 'teens',
			'title'   => 'Pregnant teens need a little more',
			'audio'   => $a . '07-teens.mp3',
			'seconds' => 41,
			'script'  => 'Pregnant teenagers have all of the same nutrient requirements compared to non-teenage pregnancies, but also require some additional nutrients since they are still growing. For example, non-teenage pregnant women require 1000mg of calcium per day, whereas pregnant teenagers require 1300mg per day. Pregnant teenagers also require additional magnesium, phosphorus, and zinc as well. Pregnant teenagers are at higher risk for preeclampsia, and their babies are at higher risk for prematurity and low birth weight. Pregnant teens also often need extra encouragement to obtain adequate prenatal care, breastfeed, and get additional support services.',
			'html'    => '<p>Pregnant teens have the same nutrient needs as other pregnant women, plus additional nutrients because they are still growing.</p><table><thead><tr><th>Per day</th><th>Pregnant woman</th><th>Pregnant teen</th></tr></thead><tbody><tr><td>Calcium</td><td>1000 mg</td><td>1300 mg</td></tr><tr><td>Magnesium</td><td>350–360 mg</td><td>400 mg</td></tr><tr><td>Phosphorus</td><td>700 mg</td><td>1250 mg</td></tr><tr><td>Zinc</td><td>11 mg</td><td>12 mg</td></tr></tbody></table><p>Pregnant teens are at higher risk for preeclampsia, and their babies for prematurity and low birth weight. They often need extra encouragement to get prenatal care, breastfeed and use support services.</p>',
			'block'   => array(
				'type'    => 'compare',
				'image'   => $a . 'teen.jpg',
				'lead'    => 'Pregnant teens have the same needs as other pregnant women — plus extra nutrients, because <strong>they are still growing</strong>.',
				'a'       => 'Pregnant woman',
				'b'       => 'Pregnant teen',
				'rows'    => array(
					array( 'label' => 'Calcium', 'a' => 1000, 'b' => 1300, 'a_text' => '1000 mg' ),
					array( 'label' => 'Phosphorus', 'a' => 700, 'b' => 1250, 'a_text' => '700 mg' ),
					array( 'label' => 'Magnesium', 'a' => 360, 'b' => 400, 'a_text' => '350–360 mg' ),
					array( 'label' => 'Zinc', 'a' => 11, 'b' => 12, 'a_text' => '11 mg' ),
				),
				'unit'    => 'mg a day',
				'risks'   => array( 'Higher risk of preeclampsia', 'Babies at higher risk of prematurity', 'Babies at higher risk of low birth weight' ),
				'support' => 'Pregnant teens often need extra encouragement to get prenatal care, breastfeed and use support services.',
			),
		),

		/* 8 ------------------------------------------------------------ */
		array(
			'key'     => 'scenario',
			'title'   => 'Try it: a conversation at the clinic',
			'seconds' => 75,
			'script'  => 'Practice conversation. Maria is 14 weeks pregnant. At her WIC appointment she says: I\'ve been taking two prenatal vitamins every day so the baby gets extra. Choose what you would say, then see how Maria might respond.',
			'html'    => '<p>Practice conversation. Maria is 14 weeks pregnant. At her WIC appointment she says: "I\'ve been taking two prenatal vitamins every day so the baby gets extra." The best response explains that prenatal vitamins are designed to cover pregnancy needs, that taking more rarely helps and too many can be toxic, and suggests checking with her doctor about how to take them.</p>',
			'block'   => array(
				'type'    => 'scenario',
				'image'   => $a . 'scenario.jpg',
				'who'     => 'Maria · 14 weeks pregnant',
				'note'    => 'A practice conversation. Your real conversations with participants will follow PCE guidelines and cover many topics.',
				'steps'   => array(
					array(
						'says'    => 'I\'ve been taking two prenatal vitamins every day so the baby gets extra.',
						'ask'     => 'What would you say?',
						'options' => array(
							array( 'text' => '“That\'s a great idea — more vitamins means a healthier baby.”', 'best' => false, 'why' => 'Taking additional prenatal vitamins rarely offers additional benefits, and too many vitamins can be toxic.' ),
							array( 'text' => '“Prenatal vitamins are made to cover what you need in pregnancy. Taking more rarely helps, and too many can be harmful — could you check with your doctor about how many to take?”', 'best' => true, 'why' => 'Accurate and kind: prenatal vitamins meet pregnancy needs, more is rarely better, and she should take them as directed by her doctor.' ),
							array( 'text' => '“You should stop taking vitamins.”', 'best' => false, 'why' => 'Prenatal vitamins are important in pregnancy — she should take them as directed by her doctor, not stop.' ),
						),
						'reply'   => 'Oh — I didn\'t know that. I\'ll ask my doctor at my next visit.',
					),
					array(
						'says'    => 'My doctor said my iron is a bit low. What could I eat?',
						'ask'     => 'Which meal idea helps her body absorb the most iron?',
						'options' => array(
							array( 'text' => 'Lentil soup on its own', 'best' => false, 'why' => 'Lentils are a good iron food — adding a vitamin C food would help her absorb more of that iron.' ),
							array( 'text' => 'Lentil soup with a side of strawberries', 'best' => true, 'why' => 'Iron foods eaten with vitamin C foods, like strawberries, help increase iron absorption.' ),
						),
						'reply'   => 'Strawberries with dinner — I can do that!',
					),
				),
				'tip'     => 'Starting with an open question — “What have you heard about taking prenatal vitamins?” — helps participants share what they already know.',
			),
		),

		/* 9 ------------------------------------------------------------ */
		array(
			'key'      => 'check1',
			'title'    => 'Quick check 1',
			'audio'    => $a . '09-check-1.mp3',
			'seconds'  => 30,
			'script'   => 'True or false? The ChooseMyPlate recommendations during pregnancy are very similar to the general ChooseMyPlate recommendations.',
			'question' => array(
				'type'               => 'tf',
				'prompt'             => 'True or false? The MyPlate recommendations during pregnancy are very similar to the general MyPlate recommendations.',
				'answer'             => true,
				'feedback_correct'   => 'You\'re correct! The MyPlate recommendations during pregnancy are very similar to the general MyPlate recommendations.',
				'feedback_incorrect' => 'Not quite — the statement is true. MyPlate in pregnancy is very similar; pregnant women also need extra calories.',
				'explain'            => 'plate',
			),
		),

		/* 10 ----------------------------------------------------------- */
		array(
			'key'      => 'check2',
			'title'    => 'Quick check 2',
			'audio'    => $a . '10-check-2.mp3',
			'seconds'  => 40,
			'script'   => 'Which of the following statements are accurate related to iron and pregnancy? Select all that apply.',
			'question' => array(
				'type'               => 'mr',
				'prompt'             => 'Which of these statements about iron and pregnancy are accurate? Select all that apply.',
				'options'            => array(
					array( 'text' => 'Blood volume increases 50% during pregnancy', 'correct' => true ),
					array( 'text' => 'Women need to consume less iron while pregnant' ),
					array( 'text' => 'Most prenatal vitamins contain the recommended amount of iron for a pregnant woman', 'correct' => true ),
					array( 'text' => 'Anemia developed during pregnancy is not associated with any poor outcomes' ),
				),
				'feedback_correct'   => 'That\'s right! You selected the correct statements. Good work!',
				'feedback_incorrect' => 'The accurate statements are: blood volume increases 50% during pregnancy, and most prenatal vitamins contain the recommended amount of iron for a pregnant woman.',
				'explain'            => 'iron',
			),
		),

		/* 11 ----------------------------------------------------------- */
		array(
			'key'     => 'wrap',
			'title'   => 'Key takeaways',
			'seconds' => 45,
			'script'  => 'Key takeaways. Eat a well-balanced diet from all five food groups, with extra calories. Take prenatal vitamins as directed by a doctor; more is rarely better and too many can be toxic. Folic acid: 400 micrograms a day for women who may become pregnant, 600 during pregnancy. Iron: 27 milligrams a day in pregnancy, and pair iron foods with vitamin C foods. Pregnant teens need extra calcium, magnesium, phosphorus and zinc, and extra encouragement.',
			'html'    => '<ul><li>Eat a well-balanced diet from all five food groups — with extra calories.</li><li>Take prenatal vitamins as directed by a doctor. More is rarely better; too many can be toxic.</li><li>Folic acid: 400 mcg a day if you may become pregnant; 600 mcg a day while pregnant.</li><li>Iron: 27 mg a day in pregnancy. Pair iron foods with vitamin C foods.</li><li>Pregnant teens need extra calcium, magnesium, phosphorus and zinc — and extra encouragement.</li></ul>',
			'block'   => array(
				'type'  => 'takeaways',
				'lead'  => 'Five things to remember — and to share with participants.',
				'items' => array(
					array( 'big' => '5', 'small' => 'food groups', 'text' => 'Eat a well-balanced diet from all five food groups — with extra calories.' ),
					array( 'big' => 'As directed', 'small' => 'prenatal vitamins', 'text' => 'Take prenatal vitamins as directed by a doctor. More is rarely better; too many can be toxic.' ),
					array( 'big' => '400 → 600', 'small' => 'mcg folic acid', 'text' => '400 mcg a day if you may become pregnant; 600 mcg a day while pregnant.' ),
					array( 'big' => '27 mg', 'small' => 'iron a day', 'text' => 'Iron needs rise 50% in pregnancy. Pair iron foods with vitamin C foods.' ),
					array( 'big' => 'Teens', 'small' => 'need a little more', 'text' => 'Extra calcium, magnesium, phosphorus and zinc — and extra encouragement.' ),
				),
				'next'  => 'Next in this course: Module 3 — Weight Gain, Food Safety, and Fluid Needs.',
			),
		),
	),
);
