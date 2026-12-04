<?php
/**
 * NoteSphere System Evaluation Questionnaire.
 * 30 Likert items (5 = Strongly Agree … 1 = Strongly Disagree).
 * Sections A/B are role-specific; C/D/E are answered by everyone.
 */

if (!isset($NS_SURVEY_QUESTIONS)) {
    $NS_SURVEY_QUESTIONS = [
        1 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can open learning materials and notes properly.', 'tl' => 'Nagagawa kong buksan nang maayos ang mga learning materials at notes.'],
        2 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can search/filter (subject, topic, professor) notes.', 'tl' => 'Nagagawa kong maghanap at mag-filter ng notes ayon sa subject, topic, at professor.'],
        3 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can preview/download supported files.', 'tl' => 'Nagagawa kong i-preview at i-download nang maayos ang mga suportadong file.'],
        4 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can rate shared notes using the 1–5 star rating feature.', 'tl' => 'Nagagawa kong magbigay ng rating sa mga shared notes gamit ang 1–5 star rating feature.'],
        5 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I see announcements relevant to my year level/section.', 'tl' => 'Nakikita ko ang mga announcement na may kaugnayan sa aking year level at section.'],
        6 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can use the Helpboard and messaging features to communicate with others.', 'tl' => 'Nagagamit ko ang Helpboard at messaging features upang makipag-ugnayan sa iba.'],
        7 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can monitor storage usage through the system.', 'tl' => 'Nagagawa kong subaybayan ang paggamit ng aking storage sa pamamagitan ng system.'],
        8 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can submit enrollment update requests through the system.', 'tl' => 'Nagagawa kong magsumite ng enrollment update request sa pamamagitan ng system.'],
        9 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can rely on the system to display accurate information when accessing learning materials and announcements.', 'tl' => 'Nagtitiwala akong tama at wasto ang impormasyong ipinapakita ng system kapag ina-access ko ang learning materials at announcements.'],
        10 => ['section' => 'A', 'roles' => ['student'], 'en' => 'I can complete my academic tasks using the available features of the system.', 'tl' => 'Nagagawa kong matapos ang aking mga gawaing pang-akademiko gamit ang mga available na feature ng system.'],

        11 => ['section' => 'B', 'roles' => ['professor'], 'en' => 'I can upload/manage materials properly.', 'tl' => 'Nagagawa kong mag-upload at mamahala ng mga learning materials nang maayos.'],
        12 => ['section' => 'B', 'roles' => ['professor'], 'en' => 'I can create and publish announcements and learning material tasks through the system.', 'tl' => 'Nagagawa kong gumawa at mag-publish ng mga announcement at learning material tasks sa pamamagitan ng system.'],
        13 => ['section' => 'B', 'roles' => ['professor'], 'en' => 'I can communicate with students using the system communication features.', 'tl' => 'Nagagawa kong makipag-ugnayan sa mga estudyante gamit ang communication features ng system.'],
        14 => ['section' => 'B', 'roles' => ['professor'], 'en' => 'I can monitor storage usage through the system.', 'tl' => 'Nagagawa kong subaybayan ang paggamit ng storage sa pamamagitan ng system.'],

        15 => ['section' => 'C', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can complete the OTP verification process within a reasonable time.', 'tl' => 'Nagagawa kong makumpleto ang OTP verification sa loob ng angkop na oras.'],
        16 => ['section' => 'C', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can search, preview, and download learning materials without long delays.', 'tl' => 'Nagagawa kong maghanap, mag-preview, at mag-download ng learning materials nang hindi nakararanas ng matagal na paghihintay.'],
        17 => ['section' => 'C', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can view announcements and messages without long delays.', 'tl' => 'Nakikita ko ang mga announcement at messages nang hindi nakararanas ng matagal na paghihintay.'],
        18 => ['section' => 'C', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can use the system on mobile or desktop without excessive resource consumption or slow performance.', 'tl' => 'Nagagamit ko ang system sa aking mobile device o desktop nang hindi ito masyadong nagpapabagal sa aking device.'],
        19 => ['section' => 'C', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can use the system smoothly even when multiple users are accessing it and uploading materials.', 'tl' => 'Nagagamit ko nang maayos ang system kahit maraming users ang sabay-sabay na gumagamit at nag-a-upload ng learning materials.'],

        20 => ['section' => 'D', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can easily understand the modular structure of the system code.', 'tl' => 'Madali kong nauunawaan kung paano nakaayos sa magkakahiwalay na bahagi o modules ang code ng system.'],
        21 => ['section' => 'D', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can easily identify and trace errors using the system logs and debugging tools.', 'tl' => 'Madali kong natutukoy at nasusubaybayan ang mga error gamit ang logs at debugging tools ng system.'],
        22 => ['section' => 'D', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can easily modify and test system functions when changes are needed.', 'tl' => 'Madali kong nababago at nasusubukan ang mga function ng system kapag kinakailangan ang mga pagbabago.'],
        23 => ['section' => 'D', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can reuse existing system components for other functions or modules.', 'tl' => 'Nagagamit ko muli ang mga kasalukuyang components ng system para sa iba pang functions o modules.'],
        24 => ['section' => 'D', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I recommend this architecture for future enhancements.', 'tl' => 'Inirerekomenda ko ang disenyo at pagkakaayos ng system para sa mga susunod pang pagpapabuti.'],

        25 => ['section' => 'E', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I am confident my personal information and account details are protected from unauthorized access.', 'tl' => 'Kumpiyansa akong protektado ang aking personal na impormasyon at account details laban sa hindi awtorisadong pag-access.'],
        26 => ['section' => 'E', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can access only the information and features permitted for my account role.', 'tl' => 'Nagagawa ko lamang i-access ang impormasyon at mga feature na pinahihintulutan para sa aking account role.'],
        27 => ['section' => 'E', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can rely on the system to preserve the accuracy and integrity of learning materials and information.', 'tl' => 'Nagtitiwala akong napapanatili ng system ang katumpakan at integridad ng mga learning materials at impormasyong aking ina-access.'],
        28 => ['section' => 'E', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I can verify that the system recognizes my account and identity correctly when I log in.', 'tl' => 'Napapatunayan kong tama ang pagkilala ng system sa aking account at pagkakakilanlan kapag ako ay nagla-log in.'],
        29 => ['section' => 'E', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I receive confirmation or a record of important actions such as submitting a request or uploading a note.', 'tl' => 'Nakakatanggap ako ng kumpirmasyon o record ng mahahalagang aksyong ginagawa ko sa system, tulad ng pagsusumite ng request o pag-upload ng note.'],
        30 => ['section' => 'E', 'roles' => ['student', 'professor', 'admin'], 'en' => 'I am confident my submitted actions cannot be falsely attributed to another user.', 'tl' => 'Kumpiyansa akong hindi maaaring maling maiugnay sa ibang user ang mga aksyon at transaksyong aking isinumite.'],
    ];
}

if (!isset($NS_SURVEY_SECTIONS)) {
    $NS_SURVEY_SECTIONS = [
        'A' => ['title' => 'Functional Suitability – Students', 'roles' => ['student']],
        'B' => ['title' => 'Functional Suitability – Professors', 'roles' => ['professor']],
        'C' => ['title' => 'Performance Efficiency – All Respondents', 'roles' => ['student', 'professor', 'admin']],
        'D' => ['title' => 'Maintainability', 'roles' => ['student', 'professor', 'admin']],
        'E' => ['title' => 'Security – All Respondents', 'roles' => ['student', 'professor', 'admin']],
    ];
}

function ns_survey_questions_for_role(string $role): array
{
    global $NS_SURVEY_QUESTIONS;

    $out = [];

    foreach ($NS_SURVEY_QUESTIONS as $num => $question) {
        if (in_array($role, $question['roles'], true)) {
            $out[$num] = $question;
        }
    }

    return $out;
}
