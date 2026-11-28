<?php

require_once __DIR__ . '/public-pages-lib.php';

$page = [
    'path' => '/staying-in-blakeney',
    'title' => 'Staying in Blakeney, North Norfolk',
    'label' => 'Staying in Blakeney',
    'description' => 'Plan a self-catering stay in Blakeney, with practical advice on the quay, the Norfolk Coast Path, tide times and seal trips from Morston.',
    'image' => '',
];

ob_start();
?>
<section class="ps-intro">
    <p class="ps-kicker">North Norfolk</p>
    <h1>Staying in Blakeney</h1>
    <p>Start at the quay and take in the salt marsh from the shore. Plan seal trips and longer walks separately, as boat times, tides and path conditions can change.</p>
</section>
<div class="ps-guide">
    <nav class="ps-guide-nav" aria-label="On this page">
        <h2>Plan your stay</h2>
        <ul>
            <li><a href="#walking">Walks from Blakeney</a></li>
            <li><a href="#seals">Seal trips from Morston</a></li>
            <li><a href="#tides">Tides and parking</a></li>
            <li><a href="#cottages">Choosing a cottage</a></li>
        </ul>
    </nav>
    <div class="ps-guide-copy">
        <section aria-labelledby="walking">
            <h2 id="walking">Walks from Blakeney Quay</h2>
            <p>For a short walk, start with the quay and the marsh views. If you want a longer outing, the National Trust has a circular route through Blakeney Freshes and Friary Hills. Check the route notes if you need firm surfaces or level access.</p>
            <p>Check for diversions before setting out towards Morston or Stiffkey. Take the signed route and allow time to turn back if conditions change.</p>
            <a href="https://www.nationaltrust.org.uk/visit/norfolk/blakeney-national-nature-reserve/blakeney-freshes-and-friary-hills-circular-walk">National Trust walk through Blakeney Freshes and Friary Hills</a>
            <a href="https://www.nationaltrust.org.uk/visit/norfolk/blakeney-national-nature-reserve/blakeney-to-stiffkey-coastal-walk">National Trust route from Blakeney to Stiffkey</a>
        </section>
        <section aria-labelledby="seals">
            <h2 id="seals">See the seals at Blakeney Point</h2>
            <p>For seal watching, look for a boat trip from Morston Quay. Check the departure point and time with your operator when you book, as sailings depend on the tide. Leave time to get from Blakeney village to the quay.</p>
            <a href="https://www.nationaltrust.org.uk/visit/norfolk/morston-quay/seal-trips-from-morston-quay">National Trust guide to seal trips from Morston Quay</a>
        </section>
        <section aria-labelledby="tides">
            <h2 id="tides">Check tides and parking</h2>
            <p>Check the tide times and local notices on the day. Follow signed paths and never try to cross the harbour on foot to reach Blakeney Point. Pay attention to car park signs and any notices about flooding.</p>
            <p>Confirm your cottage’s parking arrangements before you travel. Parking, stairs and access vary between properties. Each cottage page gives you the details for that stay.</p>
            <a href="https://www.nationaltrust.org.uk/visit/norfolk/blakeney-national-nature-reserve">Blakeney National Nature Reserve access and parking information</a>
            <a href="https://www.nationaltrust.org.uk/visit/norfolk/morston-quay/kayaking-at-morston-quay">National Trust local tide and water safety information</a>
        </section>
        <section aria-labelledby="cottages">
            <h2 id="cottages">Choose a self-catering cottage in Blakeney</h2>
            <p>Use the cottage comparison to check sleeping arrangements and find the best fit for your stay. Once you’ve chosen a cottage, check your dates and enquire directly with us.</p>
            <div class="ps-actions">
                <a class="ps-action" href="/cottages">Compare cottages</a>
                <a class="ps-link" href="/#home-availability">Check availability <span aria-hidden="true">→</span></a>
            </div>
        </section>
    </div>
</div>
<?php
$main = (string) ob_get_clean();
public_pages_send($page, $main);
