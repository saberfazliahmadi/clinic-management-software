<?php
// Add your custom css files here. (will be located in header)
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
$extra_links_header = '
<!-- MD.BootstrapPersianDateTimePicker css -->
<link href="'.url('back/vendors/MD.BootstrapPersianDateTimePicker/Content/MdBootstrapPersianDateTimePicker/jquery.Bootstrap-PersianDateTimePicker.css').'" rel="stylesheet">' ;

// Add your custom js files here. (will be located in footer)
$extra_links_footer = '
<!-- jQuery Tags Input -->
<script src="'.url('back/vendors/jquery.tagsinput/src/jquery.tagsinput.js').'"></script>' ;

// Call the header include.
include 'layout/header.php' ;

echo '
<!-- page content -->
<div class="right_col" role="main" >
    
    <div style="width: 100%;height: 50px;padding: 0px 0;" >
        <div class="col-md-11 col-sm-11 col-xs-11">
            <center>
            <h3 style="text-align:center;">
                '.e($title_of_page).'
            </h3>
            </center>
        </div>
        <div class="col-md-1 col-sm-1 col-xs-1">
            <h5 title="Total Number of Submitted Patients">
                Total Patients
                '.e($number_of_total_clinic_patients).'
            </h5>
        </div>
	</div>
    
    <div class="col-md-12 col-sm-12 col-xs-12">' ;

    // START of If user came to this page from route('patients.create')
    if( Route::currentRouteName() === 'patients.create' )
    {
        echo '
        <form method="post" action="'.route('patients.store').'" data-parsley-validate class="form-horizontal form-label-left" style="text-align:left!important;direction:ltr!important;font-size:15pt;" id="medical-file-form" >
            <input type="hidden" name="_token" value="'.csrf_token().'" >
            <input type="hidden" name="_method" value="post" >
            
          <div class="form-group">
            <label class="control-label col-md-3 col-sm-3 col-xs-12" for="first-name" title="Maximum 35 words" >
                Name
            <span class="required">*</span>
            </label>
            <div class="col-md-6 col-sm-6 col-xs-12">
              <input type="text" name="patient_first_name" value="' . e(old('patient_first_name')) . '" required class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false">
              <span class="fa fa-user form-control-feedback right" aria-hidden="true"></span>
            </div>
          </div>
          
          <div class="form-group">
            <label class="control-label col-md-3 col-sm-3 col-xs-12" for="last-name" title="Maximum 35 words" >
                Family
            <span class="required">*</span>
            </label>
            <div class="col-md-6 col-sm-6 col-xs-12">
              <input type="text" name="patient_last_name" value="' . e(old('patient_last_name')) . '" required class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" >
              <span class="fa fa-user form-control-feedback right" aria-hidden="true"></span>
            </div>
          </div>
          
          <div class="form-group">
            <label class="control-label col-md-3 col-sm-3 col-xs-12" title="Maximum 20 words" >
                Mobile Number
            <span class="required">*</span>
            </label>
            <div class="col-md-6 col-sm-6 col-xs-12">
              <input type="text" name="patient_mobile_number" value="' . e(old('patient_mobile_number')) . '" required class="form-control col-md-7 col-xs-12 has-feedback-right"  autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" />
              <span class="fa fa-phone form-control-feedback right" aria-hidden="true"></span>
            </div>
          </div>
          
          <div class="form-group">
            <label class="control-label col-md-3 col-sm-3 col-xs-12" title="Maximum 50 words" >
                Nationality Number
            </label>
            <div class="col-md-6 col-sm-6 col-xs-12">
              <input type="text" name="patient_nationality_number" value="' . e(old('patient_nationality_number')) . '" class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" >
              <span class="fa fa-user form-control-feedback right" aria-hidden="true"></span>
            </div>
          </div>
          
          <div class="form-group">
          
            <label class="control-label col-md-3 col-sm-3 col-xs-12" title="Maximum 20 words">
                Date of Appointment
            </label>
            
            <div class="form-group col-md-6 col-sm-6 col-xs-12" >
                <div class="input-group date" >
                    <input type="text" class="form-control col-md-7 col-xs-12" id="dateMiladi" placeholder="Choose a Date" data-mddatetimepicker="true" data-trigger="click" data-targetselector="#dateMiladi" data-enabletimepicker="false"
        data-placement="bottom" data-disablebeforetoday="false" data-isgregorian="true" value="' . e(old('patient_last_appointment_date')) . '" name="patient_last_appointment_date" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" />
                    <span class="input-group-addon">
                        <span class="glyphicon glyphicon-calendar" style="opacity: 0.5;" ></span>
                    </span>
                </div>
            </div>
             
          </div> 
          
        <br>
        <center>
            <span data-toggle="collapse" data-target="#more_details" class="btn-primary btn-lg" type="button" style="cursor:pointer;color:gray;background-color:white;border:1px solid #bfbdbd;" >
                <span class="glyphicon glyphicon-plus" aria-hidden="true" style="color:#ccc;margin-left:5px;" ></span>
                More Details
            </span>
        </center>
        <br>

        <div id="more_details" class="collapse col-md-12 col-sm-12 col-xs-12">


          <div class="form-group">
            <label class="control-label col-md-3 col-sm-3 col-xs-12">
                Birth Date
            </label>
            
            <div class="col-md-6 col-sm-6 col-xs-12" >
                <input type="text" name="patient_birth_day" value="' . e(old('patient_birth_day')) . '" class="form-control col-md-7 col-xs-12 has-feedback-right" id="dateBirth" data-mddatetimepicker="true" data-trigger="click" data-targetselector="#dateBirth" data-enabletimepicker="false" data-placement="bottom" data-isgregorian="true" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" />
                <span class="glyphicon glyphicon-calendar form-control-feedback right" aria-hidden="true"></span>
            </div>
          </div>
          
          <div class="form-group">
            <label class="control-label col-md-3 col-sm-3 col-xs-12" >
                Address
            </label>
            <div class="col-md-6 col-sm-6 col-xs-12">
              <input type="text" name="patient_address" value="' . e(old('patient_address')) . '" class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" >
              <span class="fa fa-location-arrow form-control-feedback right" aria-hidden="true"></span>
            </div>
          </div>
          
          <div class="form-group">
            <label class="control-label col-md-3 col-sm-3 col-xs-12"  >
                Phone Number 
            </label>
            <div class="col-md-6 col-sm-6 col-xs-12">
              <input type="text" name="patient_phone_number" value="' . e(old('patient_phone_number')) . '" class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" >
              <span class="fa fa-phone form-control-feedback right" aria-hidden="true"></span>
            </div>
          </div>
          
          <div class="form-group">
            <label class="control-label col-md-3 col-sm-3 col-xs-12" >
                Email Address 
            </label>
            <div class="col-md-6 col-sm-6 col-xs-12">
              <input type="text" name="patient_email_address" value="' . e(old('patient_email_address')) . '" class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" > 
              <span class="fa fa-envelope form-control-feedback right" aria-hidden="true"></span>
            </div>
          </div>
          
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12">
                    Marital Status
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                    <div class="col-md-12 col-sm-12 col-xs-12 btn-group btn-group-justified" >
                  
                    <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                      <input type="radio" name="patient_relationship_status" value="divorced" > Divorced
                    </label>
                    
                    <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                      <input type="radio" name="patient_relationship_status" value="married" > Married
                    </label>
                    
                    <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                      <input type="radio" name="patient_relationship_status" value="single"  > Single
                    </label> 
                    
                  </div>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12">
                    Gender
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                  <div class="col-md-12 col-sm-12 col-xs-12 btn-group btn-group-justified" >
                    <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                      <input type="radio" name="patient_gender" value="male" > Male
                    </label>
                    <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                      <input type="radio" name="patient_gender" value="female" > Female
                    </label>
                  </div>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12">
                    patient surgery history
                </label>
                <div class="col-md-6 col-sm-12 col-xs-12"  >
                  <input id="tags_1" type="text" name="patient_surgery_history" value="' . e(old('patient_surgery_history')) . '" class="tags form-control" > 
                  <div id="suggestions-container" style="position: relative; float: right; width: 250px; margin: 10px;"></div>
                </div>
              </div>
       
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12">
                    patient disease background
                </label>
                <div class="col-md-6 col-sm-12 col-xs-12"  >
                  <input id="tags_2" type="text" name="patient_disease_background" value="' . e(old('patient_disease_background')) . '" class="tags form-control" > 
                  <div id="suggestions-container" ></div>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12">
                    patient medication history
                </label>
                <div class="col-md-6 col-sm-12 col-xs-12"  >
                  <input id="tags_3" type="text" name="patient_medication_history" value="' . e(old('patient_medication_history')) . '" class="tags form-control" > 
                  <div id="suggestions-container" ></div>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12">
                    patient allergies history
                </label>
                <div class="col-md-6 col-sm-12 col-xs-12" >
                  <input id="tags_4" type="text" name="patient_allergies_history" value="' . e(old('patient_allergies_history')) . '" class="tags form-control" > 
                  <div id="suggestions-container" ></div>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12">
                    patient more description
                </label>
                <div class="col-md-6 col-sm-12 col-xs-12">
                    <textarea name="patient_more_description" id="descr" class="form-control" rows="4" cols="50" style="overflow:auto;">' . e(old('patient_more_description')) . '</textarea>
                </div>
              </div>
              
              <br>
              <hr style="width:1px;" >
              <br>
              <br>
              <hr style="width:1px;" >
              <br>
                  
            </div>
    
            <div class="form-group" style="margin-top:40px;">
                <div class="form-group col-md-12 col-sm-12 col-xs-12 ">
                
                    <div class="col-md-12 col-sm-12 col-xs-12">
                        <button type="submit" name="booking_status" class="btn btn-success btn-lg btn-block uiuxtrick" style="margin-bottom:0px;margin-right:0px;font-size:28px;position: fixed;bottom: 0px;right: 0px;z-index: 1;"  >
                            <i class="fa fa-folder-open-o" aria-hidden="true"></i> Submit
                        </button>				
                    </div>
                    
                </div>
            </div>
              
        </form>';
    }
    // END of If user came to this page from route('patients.create')

    // START of If user came to this page from route('patients.update')
    else
    {
        // Encrypt patient_id for 1 time and use it for several time on below code
        $encrypted_patient_id = encryptDecrypt('encrypt', $result_edit_patient_form->patient_id );

        echo '
        <form method="POST" action="'.route('patients.update' , $encrypted_patient_id ).'" data-parsley-validate class="form-horizontal form-label-left" style="text-align:left!important;direction:ltr!important;font-size:15pt;" id="medical-file-form" >
            <input type="hidden" name="_token" value="' . csrf_token() . '" >
            <input type="hidden" name="_method" value="put" >
            
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12" for="first-name" title="Maximum 35 words">
                    Name
                <span class="required">*</span>
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                  <input type="text" name="patient_first_name" value="' .e($result_edit_patient_form->patient_first_name). '" required class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false">
                  <span class="fa fa-user form-control-feedback right" aria-hidden="true"></span>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12" for="last-name" title="Maximum 35 words">
                    Family
                <span class="required">*</span>
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                  <input type="text" name="patient_last_name" value="' .e($result_edit_patient_form->patient_last_name). '" required class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" >
                  <span class="fa fa-user form-control-feedback right" aria-hidden="true"></span>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12" title="Maximum 20 words" >
                    Mobile Number
                <span class="required">*</span>
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                  <input type="text" name="patient_mobile_number" value="' .e($result_edit_patient_form->patient_mobile_number). '" required class="form-control col-md-7 col-xs-12 has-feedback-right"  autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" />
                  <span class="fa fa-phone form-control-feedback right" aria-hidden="true"></span>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12" title="Maximum 50 words" >
                    Nationality Number
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                  <input type="text" name="patient_nationality_number" value="' .e($result_edit_patient_form->patient_nationality_number). '" class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" >
                  <span class="fa fa-user form-control-feedback right" aria-hidden="true"></span>
                </div>
              </div> ' ;

                // If the length of this variable was more than 2 character,
                // it means this patient has at least 1 appointment in database.
                if( strlen($result_show_all_appointments_of_this_id ) > 2 )
                {
                  echo '
                  <div class="form-group">
                    
                    <br>
                    <center>
                        <span data-toggle="collapse" data-target="#more_appointment" title="The last appointment date and time you submitted for this patient" class="btn-primary btn-lg" type="button" style="cursor:pointer;color:gray;background-color:white;border:1px solid #bfbdbd;" >
                            <span class="glyphicon glyphicon-plus" aria-hidden="true" style="color:#ccc;margin-left:5px;" ></span>
                            Last Appointments ('.$result_show_all_appointments_of_this_id->count().')
                        </span>
                    </center>
                    <br>
                    
                    <div id="more_appointment" class="collapse col-md-12 col-sm-12 col-xs-12">
                        <div class="form-group col-md-12 col-sm-12 col-xs-12" >
                            <div class="input-group date" >';

                            foreach ($result_show_all_appointments_of_this_id as $key_2)
                            {
                                echo '
                                <div class="well form-group btn-default well" style="display:inline-block;text-align:center;font-weight:normal;font-size:14px;border:1px solid #ccc;">
                                    <span>
                                        ' . e($key_2->appointment_date) . ' => ' . e($key_2->appointment_time) . '
                                    </span>';
                                    if( $key_2->isCanceled() )
                                    {
                                       echo '
                                       <span class="label label-danger" style="font-size:12px;" >Canceled</span>' ;
                                    }
                                    elseif( $key_2->appointment_status === '1' && $key_2->appointment_status_unique === '0' )
                                    {
                                       echo '
                                       <span class="glyphicon glyphicon-refresh" aria-hidden="true" style="margin-left:5px;" title="Waiting to be visited..." ></span>' ;
                                    }
                                    elseif( $key_2->appointment_status === '0' && $key_2->appointment_status_unique === '1' )
                                    {
                                        echo '
                                       <span class="glyphicon glyphicon-ok" aria-hidden="true" style="margin-left:5px;" title="Visited" ></span>' ;
                                    }

                                    echo '
                                    <span>
                                        <br>';
                                        if(strlen((string) $key_2->appointment_child_dr_related_name) > 0)
                                        {
                                            echo '<span title="Related Doctors Name">'.e($key_2->appointment_child_dr_related_name).'</span>' ;
                                        }
                                        else
                                        {
                                            echo '&nbsp;' ;
                                        }
                                        echo '
                                    </span>
                                    
                                    <span>
                                        <br>';
                                        if($key_2->appointment_received_financial_status > 0)
                                        {
                                            echo '$'.e($key_2->appointment_received_financial_status).'<span class="fa fa-money" aria-hidden="true" style="margin-left:5px;font-size:20px;" title="Money of Appointment Received" ></span>' ;
                                        }
                                        else
                                        {
                                            echo '&nbsp;' ;
                                        }
                                        echo '
                                    </span>
                                    
                                    <span>
                                        <div >' ;
                                            $appointment_of_button = $key_2 ;
                                            include 'layout/appointment_cancel_button.php' ;
                                            include 'layout/appointment_schedule_button.php' ;
                                            echo '
                                            <button type="submit" form="delete_form" formaction="'.route('appointments.destroy' , [ 'appointment_id' => $key_2->appointment_id ] ).'" style="color: white; font-size: 13px; background-color:#5A738E;border:1px solid #5A738E; " class="btn btn-success" title="Delete this Appointment" ' ; ?> onclick="return confirm('Are you sure to delete this appointment?')" <?php echo ' >
                                                <i class="fa fa-trash-o" aria-hidden="true" ></i>
                                                Delete
                                            </button>
                                        </div>
                                    </span>
                                    
                                </div>&nbsp;';
                            }

                            echo '
                            </div>
                        </div>
                  </div> ';
                }

              echo '
              <div class="form-group">
              
                <label class="control-label col-md-3 col-sm-3 col-xs-12" title="Maximum 20 words" >
                    Change Date of Last Appointment
                </label>
                
                <div class="form-group col-md-6 col-sm-6 col-xs-12" >
                    <div class="input-group date" id="datetimepicker7" >
                        <input type="text" class="form-control col-md-7 col-xs-12" data-name="datepicker1" id="dateMiladi" data-englishnumber="true" placeholder="Choose Date" data-mddatetimepicker="true" data-trigger="click" data-targetselector="#dateMiladi" data-enabletimepicker="false"
            data-placement="bottom" data-disablebeforetoday="false" data-isgregorian="true" value="' .e($result_edit_patient_form->patient_last_appointment_date). '" name="patient_last_appointment_date" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" />
                        <span class="input-group-addon">
                            <span class="glyphicon glyphicon-calendar" style="opacity: 0.5;" ></span>
                        </span>
                    </div>
                </div>
                
                <div class="col-md-12 col-sm-12 col-xs-12" >
                    <b>
                      <center>
                          <span data-name="getValue1" class="btn btn-success uiuxtrick" >
                            Book a New Appointment Time for This Date
                            <span class="glyphicon glyphicon-time" aria-hidden="true"></span>
                          </span>
                      </center>
                    </b>
                </div>
                
              </div>
                           
            <br>
            <center>
                <div class="col-md-12 col-sm-12 col-xs-12">
                    <center>
                        <div class="col-md-4 col-sm-3 col-xs-3" style="float:left;font-size:13px;" >
                            <span>
                                <button type="submit" form="delete_form" formaction="'.route('patients.destroy' , [ 'encrypted_patient_id' => $encrypted_patient_id ] ).'" style="float:left;color: white; font-size: 13px; float: left;background-color:#5A738E;border:1px solid #5A738E;" class="btn btn-success" title="Delete This Patient" ' ; ?> onclick="return confirm('Are you sure to delete this patient?')" <?php echo ' >
                                    <i class="fa fa-trash-o" aria-hidden="true" ></i>
                                    Delete this Patient
                                </button>
                            </span>
                        </div>
                        <div class="col-md-5 col-sm-6 col-xs-6" style="float:left;" >
                            <span data-toggle="collapse" data-target="#more_details" class="btn-primary btn-lg" type="button" style="cursor:pointer;color:gray;background-color:white;border:1px solid #bfbdbd;" >
                                <span class="glyphicon glyphicon-plus" aria-hidden="true" style="color:#ccc;margin-left:5px;" ></span>
                                More Details
                            </span>
                        </div>' ;

                        // If the user has an upper level of global.admin_level then show route users.edit to him
                        if( Auth::user()->user_level >= config('global.admin_level') )
                        {
                            echo '
                            <div class="col-md-3 col-sm-3 col-xs-3" style="float:right;" >
                                <a href="'.route('ehr.create' , [ 'encrypted_patient_id' => $encrypted_patient_id ] ).'" class="btn btn-success uiuxtrick" title="Display ' .e($result_edit_patient_form->patient_first_name). ' ' .e($result_edit_patient_form->patient_last_name). ' EHR Document" style="color: white; background-color:#73879C;border:1px solid #5A738E;" >
                                  <i class="fa fa-clone"></i> EHR Document
                                </a>
                            </div>';
                        }

                    echo '
                    </center>
                </div>
            </center>
            <br>
        
            <div id="more_details" class="collapse col-md-12 col-sm-12 col-xs-12" style="margin-top:20px;" >
            
                <p class="text-center">
                This Profile Created at: '.e($result_edit_patient_form->created_at).'
                <br>
                This Profile Last Updated at: '.e($result_edit_patient_form->updated_at).'
                </p>
    
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12">
                    Birth Date
                </label>
                
                <div class="col-md-6 col-sm-6 col-xs-12" >
                    <input type="text" name="patient_birth_day" value="' .e($result_edit_patient_form->patient_birth_day). '" class="form-control col-md-7 col-xs-12 has-feedback-right" id="dateBirth" data-mddatetimepicker="true" data-trigger="click" data-targetselector="#dateBirth" data-enabletimepicker="false" data-placement="bottom" data-isgregorian="true" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" />
                    <span class="glyphicon glyphicon-calendar form-control-feedback right" aria-hidden="true"></span>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12" >
                    Address
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                  <input type="text" name="patient_address" value="' .e($result_edit_patient_form->patient_address). '" class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" >
                  <span class="fa fa-location-arrow form-control-feedback right" aria-hidden="true"></span>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12" >
                    Phone Number 
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                  <input type="text" name="patient_phone_number" value="' .e($result_edit_patient_form->patient_phone_number). '" class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" >
                  <span class="fa fa-phone form-control-feedback right" aria-hidden="true"></span>
                </div>
              </div>
              
              <div class="form-group">
                <label class="control-label col-md-3 col-sm-3 col-xs-12" >
                    Email Address 
                </label>
                <div class="col-md-6 col-sm-6 col-xs-12">
                  <input type="text" name="patient_email_address" value="' .e($result_edit_patient_form->patient_email_address). '" class="form-control col-md-7 col-xs-12 has-feedback-right" autocomplete="off" aria-autocomplete="list" aria-expanded="false" aria-haspopup="true" role="combobox" spellcheck="false" > 
                  <span class="fa fa-envelope form-control-feedback right" aria-hidden="true"></span>
                </div>
              </div>';

                    $divorced_text_trick = '' ;
                    $married_text_trick = '' ;
                    $single_text_trick = '' ;

                    if( $result_edit_patient_form->patient_relationship_status === 'divorced' )
                    {
                        $divorced_text_trick = 'checked' ;
                    }
                    elseif ( $result_edit_patient_form->patient_relationship_status === 'married' )
                    {
                        $married_text_trick = 'checked' ;
                    }
                    elseif ( $result_edit_patient_form->patient_relationship_status === 'single' )
                    {
                        $single_text_trick = 'checked' ;
                    }

                    echo '
                  <div class="form-group">
                    <label class="control-label col-md-3 col-sm-3 col-xs-12">
                        Marital Status
                    </label>
                    <div class="col-md-6 col-sm-6 col-xs-12">
                        <div class="col-md-12 col-sm-12 col-xs-12 btn-group btn-group-justified" >
                      
                        <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                          <input type="radio" name="patient_relationship_status" value="divorced" '.$divorced_text_trick.' > Divorced
                        </label>
                        
                        <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                          <input type="radio" name="patient_relationship_status" value="married" '.$married_text_trick.' > Married
                        </label>
                        
                        <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                          <input type="radio" name="patient_relationship_status" value="single" '.$single_text_trick.' > Single
                        </label> 
                        
                      </div>
                    </div>
                  </div>' ;

                    $male_text_trick = '' ;
                    $female_text_trick = '' ;

                    if( $result_edit_patient_form->patient_gender === 'male' )
                    {
                        $male_text_trick = 'checked' ;
                    }
                    elseif ( $result_edit_patient_form->patient_gender === 'female' )
                    {
                        $female_text_trick = 'checked' ;
                    }

                  echo '  
                  <div class="form-group">
                    <label class="control-label col-md-3 col-sm-3 col-xs-12">
                        Gender
                    </label>
                    <div class="col-md-6 col-sm-6 col-xs-12">
                      <div class="col-md-12 col-sm-12 col-xs-12 btn-group btn-group-justified" >
                        <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                          <input type="radio" name="patient_gender" value="male" '.$male_text_trick.' > Male
                        </label>
                        <label class="btn btn-default well" data-toggle-class="btn-primary" style="background-color:white;border: 1px solid #ccc;border-radius: 4px!important;margin-top:5px;margin-bottom:5px;" >
                          <input type="radio" name="patient_gender" value="female" '.$female_text_trick.' > Female
                        </label>
                      </div>
                    </div>
                  </div>
                  
                  <div class="form-group">
                    <label class="control-label col-md-3 col-sm-3 col-xs-12">
                        patient surgery history
                    </label>
                    <div class="col-md-6 col-sm-12 col-xs-12"  >
                      <input id="tags_1" type="text" name="patient_surgery_history" value="' .e($result_edit_patient_form->patient_surgery_history). '" class="tags form-control" > 
                      <div id="suggestions-container" style="position: relative; float: right; width: 250px; margin: 10px;"></div>
                    </div>
                  </div>
           
                  <div class="form-group">
                    <label class="control-label col-md-3 col-sm-3 col-xs-12">
                        patient disease background
                    </label>
                    <div class="col-md-6 col-sm-12 col-xs-12"  >
                      <input id="tags_2" type="text" name="patient_disease_background" value="' .e($result_edit_patient_form->patient_disease_background). '" class="tags form-control" > 
                      <div id="suggestions-container" ></div>
                    </div>
                  </div>
                  
                  <div class="form-group">
                    <label class="control-label col-md-3 col-sm-3 col-xs-12">
                        patient medication history
                    </label>
                    <div class="col-md-6 col-sm-12 col-xs-12"  >
                      <input id="tags_3" type="text" name="patient_medication_history" value="' .e($result_edit_patient_form->patient_medication_history). '" class="tags form-control" > 
                      <div id="suggestions-container" ></div>
                    </div>
                  </div>
                  
                  <div class="form-group">
                    <label class="control-label col-md-3 col-sm-3 col-xs-12">
                        patient allergies history
                    </label>
                    <div class="col-md-6 col-sm-12 col-xs-12" >
                      <input id="tags_4" type="text" name="patient_allergies_history" value="' .e($result_edit_patient_form->patient_allergies_history). '" class="tags form-control" > 
                      <div id="suggestions-container" ></div>
                    </div>
                  </div>
                  
                  <div class="form-group">
                    <label class="control-label col-md-3 col-sm-3 col-xs-12">
                        patient more description
                    </label>
                    <div class="col-md-6 col-sm-12 col-xs-12">
                        <textarea name="patient_more_description" id="descr" class="form-control" rows="4" cols="50" style="overflow:auto;">' .e($result_edit_patient_form->patient_more_description). '</textarea> 
                    </div>
                  </div>
                  
                  <br>
                  <hr style="width:1px;" >
                  <br>
                  <br>
                  <hr style="width:1px;" >
                  <br>
                      
                </div>
        
                <div class="form-group" style="margin-top:40px;">
                    <div class="form-group col-md-12 col-sm-12 col-xs-12 ">
                    
                        <div class="col-md-12 col-sm-12 col-xs-12">
                            <button type="submit" name="booking_status" class="btn btn-success btn-lg btn-block uiuxtrick" style="margin-bottom:0px;margin-right:0px;font-size:28px;position: fixed;bottom: 0px;right: 0px;z-index: 1;"  >
                                <i class="fa fa-folder-open-o" aria-hidden="true"></i> Update
                            </button>				
                        </div>
                        
                    </div>
                </div>
              
        </form>';

    }
    // END of If user came to this page from route('patients.update').

  echo '  
  </div>
</div>      
<!-- /page content -->' ;

// Call the footer include.
include 'layout/footer.php' ;
?>

<!-- jQuery Tags Input -->
<script>
  function onAddTag(tag) {
    alert("Add a new item: " + tag);
  }

  function onRemoveTag(tag) {
    alert("Remove this item: " + tag);
  }

  function onChangeTag(input, tag) {
    alert("Change this item: " + tag);
  }

  $(document).ready(function() {
    $('#tags_1').tagsInput({
      width: 'auto',
      height: 'auto'
    });
  });

  $(document).ready(function() {
    $('#tags_2').tagsInput({
      width: 'auto',
      height: 'auto'
    });
  });

   $(document).ready(function() {
    $('#tags_3').tagsInput({
      width: 'auto',
      height: 'auto'
    });
  });

   $(document).ready(function() {
    $('#tags_4').tagsInput({
      width: 'auto' ,
      height: 'auto'
    });
  });
</script>
<!-- /jQuery Tags Input -->

<?php
// If user came to this page from route('patients.update')
if( $title_of_page === 'Edit Patient Information' )
{
?>
    <!-- This javascript code is related to situation that we want to redirect user if click on "Set time of Appointment" button -->
    <script type="text/javascript">
    $('[data-name="getValue1"]').on('click', function ()
    {
        var getValueResult = $('[data-name="datepicker1"]').MdPersianDateTimePicker('getValue');
        if (getValueResult != "")
        {
            window.location.href = <?php echo jsonForScript(url('/appointments/create/'.$encrypted_patient_id).'/') ; ?> + getValueResult ;
        }
        else
        {
            alert('Oops, first choose a date please!!');
        }
    });
    </script>
<?php
}

// <script src="'.url('back/vendors/MD.BootstrapPersianDateTimePicker/Scripts/MdBootstrapPersianDateTimePicker/jalaali.js').'"></script>
echo '
<!-- MD.BootstrapPersianDateTimePicker js -->
<script src="'.url('back/vendors/MD.BootstrapPersianDateTimePicker/Scripts/MdBootstrapPersianDateTimePicker/jquery.Bootstrap-PersianDateTimePicker.js').'"></script>' ;
?>
